<?php
declare(strict_types=1);

function recoveryDelay(int $count): int { return [300,600,1200,1800][min(3,max(0,$count))]; }
function unresolvedGeneration(array $job): bool {
    return !empty($job['provider_id']) && !in_array($job['status'],['succeeded','failed','canceled','retry_expired','retry_canceled'],true);
}
function recoverGeneration(string $id): void {
    withRetryLock($id,static function() use ($id): void {
        $job=retryJob($id);
        if (!unresolvedGeneration($job) || retryTimestamp($job['next_check_at'])>time()) return;
        $count=(int)($job['recovery_count'] ?? 0)+1;
        $next=time()+recoveryDelay($count);
        query('UPDATE makelora_generations SET next_check_at=?,recovery_count=? WHERE id=?',[retryDate($next),$count,$id]);
        try { syncGeneration($job,true); }
        catch (ProviderFailure $error) {
            query('UPDATE makelora_generations SET next_check_at=? WHERE id=?',[retryDate(max($next,time()+$error->retryAfter)),$id]);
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
function syncDatasetExports(): void {
    foreach (datasetExportProjects() as $id) {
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
function nextEventWork(): ?int {
    $next=null;
    $consider=static function(int $at) use (&$next): void { $next=$next===null ? $at:min($next,$at); };
    $value=query("SELECT MIN(next_retry_at) FROM makelora_generations WHERE retry_enabled=1 AND provider_id IS NULL AND next_retry_at IS NOT NULL")->fetchColumn();
    if ($value) $consider(retryTimestamp($value));
    $value=query("SELECT MIN(next_check_at) FROM makelora_generations WHERE provider_id IS NOT NULL AND status NOT IN ('succeeded','failed','canceled','retry_expired','retry_canceled')")->fetchColumn();
    if ($value) $consider(retryTimestamp($value));
    // Cleanup is driven by actual retained inputs, including orphaned files
    // left before a database commit. With no inputs, no cleanup wake is armed.
    foreach ([retryPayloadDirectory(),recipeDirectory()] as $directory) {
        foreach (new DirectoryIterator($directory) as $file) {
            if (!$file->isFile() || $file->isLink()) continue;
            $name=$file->getFilename();
            if (!preg_match('/^(?:[a-f0-9]{64}\.(?:json|jpg)|\.(?:request|input)-.+)$/D',$name)) continue;
            $expiry=$file->getMTime()+GENERATION_RETRY_WINDOW+1;
            if ($expiry>time()) { $consider($expiry);continue; }
            if (str_ends_with($name,'.jpg') && !str_starts_with($name,'.input-')) {
                $active=query("SELECT COUNT(*) FROM makelora_generation_recipes r JOIN makelora_generations g ON g.id=r.generation_id WHERE r.input_key=? AND (g.status IN ('starting','processing','retry_submitting','retry_scheduled','retry_paused') OR EXISTS (SELECT 1 FROM makelora_outputs o WHERE o.generation_id=g.id AND o.deleted_at IS NULL))",[$name])->fetchColumn();
                if ($active) continue; // next state mutation wakes cleanup
            }
            $consider(time());
        }
    }
    return $next;
}
function runEventWork(): void {
    runGenerationRetryWorker();
    $rows=query("SELECT id FROM makelora_generations WHERE provider_id IS NOT NULL AND next_check_at<=UTC_TIMESTAMP() AND status NOT IN ('succeeded','failed','canceled','retry_expired','retry_canceled') ORDER BY next_check_at,id LIMIT 5")->fetchAll();
    foreach ($rows as $row) recoverGeneration($row['id']);
}
