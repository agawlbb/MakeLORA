<?php
declare(strict_types=1);

function recoveryDelay(int $count): int { return [300,600,1200,1800][min(3,max(0,$count))]; }
function unresolvedGeneration(array $job): bool {
    return !empty($job['provider_id']) && !in_array($job['status'],['succeeded','failed','canceled','retry_expired','retry_canceled'],true);
}
function recoverGeneration(string $id): void {
    withRetryLock($id,static function() use ($id): void {
        $job=retryJob($id);
        if (!unresolvedGeneration($job)) return;
        if (generationRecoveryDeadline($job)<=time()) { expireGenerationRecovery($job);return; }
        if (retryTimestamp($job['next_check_at'])>time()) return;
        $count=(int)($job['recovery_count'] ?? 0)+1;
        $next=min(generationRecoveryDeadline($job),time()+recoveryDelay($count));
        query('UPDATE makelora_generations SET next_check_at=?,recovery_count=? WHERE id=?',[retryDate($next),$count,$id]);
        try { syncGeneration($job,true); }
        catch (ProviderFailure $error) {
            query('UPDATE makelora_generations SET next_check_at=? WHERE id=?',[retryDate(min(generationRecoveryDeadline($job),max($next,time()+$error->retryAfter))),$id]);
        }
        catch (Throwable $error) {
            query('UPDATE makelora_generations SET next_check_at=? WHERE id=?',[retryDate($next),$id]);
            error_log('MakeLORA generation recovery deferred: '.get_class($error));
        }
        $fresh=retryJob($id);
        if (!unresolvedGeneration($fresh)) query('UPDATE makelora_generations SET next_check_at=? WHERE id=?',[null,$id]);
        notifyChange('gallery');
    });
}
function datasetExportProjects(): array {
    $projects=[];
    foreach (glob(datasetRoot().'/*/project.json') ?: [] as $path) {
        $p=json_decode(file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
        if (!empty($p['exportJob']) && empty($p['deleted']) && in_array($p['exportStatus'],['queued','processing'],true)) $projects[]=$p['id'];
    }
    return $projects;
}
function syncDatasetExport(string $id): void {
    {
        // Fetch outside the project lock. The saved job identity is checked
        // again before applying, so a late event cannot replace a newer export.
        $before=datasetRead($id);
        try { $job=filebeansAPI('GET','datasets/jobs/'.$before['exportJob']); }
        catch (FileBeansFailure $error) {
            if ($error->reason!=='locked') throw $error;
            $job=['state'=>'blocked','error'=>$error->getMessage()];
        }
        datasetUpdate($id,static function(&$p) use ($before,$job): void {
            if (($p['exportJob'] ?? null)!==$before['exportJob'] || !in_array($p['exportStatus'],['queued','processing'],true)) return;
            applyDatasetExport($p,$job);
        });
    }
}
function generationRecoveryDeadline(array $job): int {
    return retryTimestamp($job['created_at'] ?? null)+GENERATION_RETRY_WINDOW;
}
function actionableGeneration(array $job,?int $now=null): bool {
    $now ??= time();
    if (in_array($job['status'],['succeeded','failed','canceled','retry_expired','retry_canceled'],true) || generationRecoveryDeadline($job)<=$now) return false;
    if (!empty($job['provider_id'])) return true;
    return !empty($job['retry_enabled']) && !empty($job['retry_payload_key']) && empty($job['retry_cancelled_at']) &&
        !empty($job['next_retry_at']) && retryTimestamp($job['retry_until'])>$now;
}
function expireGenerationRecovery(array $job): void {
    global $db;
    $db ??= databaseConnection();$db->beginTransaction();
    try {
        $fresh=query('SELECT * FROM makelora_generations WHERE id=? FOR UPDATE',[$job['id']])->fetch();
        // A callback may finish between the deadline selection and this lock.
        if ($fresh && unresolvedGeneration($fresh) && generationRecoveryDeadline($fresh)<=time()) {
            retryUpdate($fresh['id'],['status'=>'unconfirmed','logs'=>'Automatic recovery ended after 12 hours. Check status manually. A later completion callback can still recover this generation.',
                'next_retry_at'=>null,'next_check_at'=>null,'manual_check_at'=>null]);
        }
        $db->commit();
    } catch (Throwable $error) { if ($db->inTransaction()) $db->rollBack();throw $error; }
}
function syncDatasetExports(): void { foreach (datasetExportProjects() as $id) syncDatasetExport($id); }
function nextPendingWork(): ?int {
    $next=null;
    $consider=static function(int $at) use (&$next): void { $next=$next===null ? $at:min($next,$at); };
    $jobs=query("SELECT * FROM makelora_generations WHERE status NOT IN ('succeeded','failed','canceled','retry_expired','retry_canceled') AND ((provider_id IS NOT NULL AND provider_id<>'' AND next_check_at IS NOT NULL) OR (retry_enabled=1 AND provider_id IS NULL AND retry_payload_key IS NOT NULL AND next_retry_at IS NOT NULL))")->fetchAll();
    foreach ($jobs as $job) {
        $at=retryTimestamp(!empty($job['provider_id']) ? $job['next_check_at']:$job['next_retry_at']);
        $consider(min($at,generationRecoveryDeadline($job)));
    }
    // Only actual expiring inputs arm cleanup. Originals supporting saved
    // outputs have no cleanup deadline, regardless of their age.
    foreach ([retryPayloadDirectory(),recipeDirectory()] as $directory) {
        foreach (new DirectoryIterator($directory) as $file) {
            if (!$file->isFile() || $file->isLink()) continue;
            $name=$file->getFilename();
            if (!preg_match('/^(?:[a-f0-9]{64}\.(?:json|jpg)|\.(?:request|input)-.+)$/D',$name)) continue;
            if (str_ends_with($name,'.jpg') && !str_starts_with($name,'.input-')) {
                $active=query("SELECT COUNT(*) FROM makelora_generation_recipes r JOIN makelora_generations g ON g.id=r.generation_id WHERE r.input_key=? AND ((g.status IN ('starting','processing','retry_submitting','retry_scheduled','retry_paused') AND g.created_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL 12 HOUR) AND ((g.provider_id IS NOT NULL AND g.provider_id<>'') OR g.retry_enabled=1)) OR EXISTS (SELECT 1 FROM makelora_outputs o WHERE o.generation_id=g.id AND o.deleted_at IS NULL))",[$name])->fetchColumn();
                if ($active) continue;
            }
            $consider($file->getMTime()+GENERATION_RETRY_WINDOW+1);
        }
    }
    return $next;
}
function runPendingWork(): void {
    // A request interrupted before a create response can leave 'starting'
    // without evidence of accepted work. Expire that uncertainty, never resubmit.
    query("UPDATE makelora_generations SET status='unconfirmed',next_retry_at=NULL,next_check_at=NULL,manual_check_at=NULL WHERE status IN ('starting','processing') AND provider_id IS NULL AND retry_enabled=0 AND created_at<=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 12 HOUR)");
    runGenerationRetryWorker();
    $rows=query("SELECT id FROM makelora_generations WHERE provider_id IS NOT NULL AND provider_id<>'' AND next_check_at IS NOT NULL AND (next_check_at<=UTC_TIMESTAMP() OR created_at<=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 12 HOUR)) AND status NOT IN ('succeeded','failed','canceled','retry_expired','retry_canceled') ORDER BY next_check_at,id LIMIT 5")->fetchAll();
    foreach ($rows as $row) recoverGeneration($row['id']);
}
