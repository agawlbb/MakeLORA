<?php
// Install outside the public document root. Never commit actual credentials.
return [
 'environment'=>'prototype',
 'open_management'=>true,
 'base_url'=>'https://your-test-host.example/makelora',
 // Optional browser origin, separate from the stable device/callback base_url.
 'browser_base_url'=>'https://your-test-host.example/makelora',
 'dsn'=>'mysql:host=database;dbname=makelora_test;charset=utf8mb4',
 'user'=>'makelora_test',
 'password'=>'configure-outside-git',
 // Shared by web and CLI workers. Must be 1–8; keep 8 unless measured load
 // supports a smaller limit. All workers must share the private directory.
 'database_connection_limit'=>8,
 // Dedicated event service; publish only through the existing TLS reverse proxy.
 'event_listen'=>'0.0.0.0:8091',
 // Optional shorter Unix socket path if the private directory path is long.
 // Must be inside private storage shared by the HTTP and event containers.
 // 'event_socket'=>'/var/www-data/makelora/events.sock',
 // Pre-create outside ALL web roots and Git checkouts, owned by the PHP user,
 // mode 0700. Sessions and the persistent provider token use mode 0600.
 // Never serve this path. Session expiry does not remove the provider token.
 // Required for Wan video validation; PHP must permit proc_open.
 // Shared dataset storage connection. Credentials stay outside Git.
 'filebeans_url'=>'https://files.example/companion',
 'filebeans_token'=>'',
 'filebeans_sources'=>['VPS'],
 // Generation trims/crops use ffmpeg, timeout and prlimit. The private-session
 // volume must be disk-backed; edited scratch is capped at 100 MB and removed after upload.
 'ffmpeg_binary'=>'/usr/bin/ffmpeg',
 'ffprobe_binary'=>'/usr/bin/ffprobe',
 'private_session_directory'=>'/var/lib/makelora/private-sessions',
];
