<?php
require __DIR__.'/config.php';
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
try {
    $pdo=db();
    $st=$pdo->query('SELECT logo_data,logo_mime,logo_path FROM settings WHERE id=1');
    $row=$st->fetch();
    if($row && !empty($row['logo_data'])) {
        $bytes=$row['logo_data'];
        if(is_resource($bytes)) $bytes=stream_get_contents($bytes);
        $mime=(string)($row['logo_mime']??'');
        if(!in_array($mime,['image/png','image/jpeg','image/gif','image/webp'],true)) $mime='application/octet-stream';
        if(is_string($bytes) && $bytes!=='') {
            header('Content-Type: '.$mime);
            header('Content-Length: '.strlen($bytes));
            echo $bytes;
            exit;
        }
    }
    // Backward compatibility for legacy installations which still have a file-path logo.
    $path=(string)($row['logo_path']??'');
    if(strpos($path,'uploads/')===0 && strpos($path,'..')===false) {
        $uploadRoot=realpath(__DIR__.'/uploads');
        $candidate=realpath(__DIR__.'/'.$path);
        if($uploadRoot && $candidate && strpos($candidate,$uploadRoot.DIRECTORY_SEPARATOR)===0 && is_file($candidate)) {
            $mime=(new finfo(FILEINFO_MIME_TYPE))->file($candidate);
            if(in_array($mime,['image/png','image/jpeg','image/gif','image/webp'],true)) {
                $legacyBytes=@file_get_contents($candidate);
                if(is_string($legacyBytes) && $legacyBytes!=='' && strlen($legacyBytes)<=4*1024*1024) {
                    $save=$pdo->prepare("UPDATE settings SET logo_path='database:logo',logo_data=?,logo_mime=?,logo_updated_at=NOW() WHERE id=1 AND (logo_data IS NULL OR OCTET_LENGTH(logo_data)=0)");
                    $save->bindValue(1,$legacyBytes,PDO::PARAM_LOB);$save->bindValue(2,$mime,PDO::PARAM_STR);$save->execute();
                    header('Content-Type: '.$mime);
                    header('Content-Length: '.strlen($legacyBytes));
                    echo $legacyBytes;
                    exit;
                }
                header('Content-Type: '.$mime);
                header('Content-Length: '.filesize($candidate));
                readfile($candidate);
                exit;
            }
        }
    }
} catch(Throwable $e) {
    error_log('TINTECH logo endpoint: '.$e->getMessage());
}
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo 'Logo not found.';
