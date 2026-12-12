<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/bootstrap.php';
function github_json(string $path): array {
    $url='https://api.github.com/repos/mrShmagen/Audit/contents/'.$path;
    $ctx=stream_context_create(['http'=>['header'=>"User-Agent: PivlandAudit\r\nAccept: application/vnd.github+json\r\n",'timeout'=>30,'follow_location'=>0]]);
    $raw=file_get_contents($url,false,$ctx,0,4000000);
    if ($raw===false) throw new RuntimeException('GitHub request failed');
    $data=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new RuntimeException('Invalid GitHub response');
    return $data;
}
try {
    $dirs=github_json('reports');
    $insert=$pdo->prepare('INSERT INTO audit_reports (report_key,store_code,audit_date,score,photos_reviewed,payload) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE report_key=report_key');
    $count=0;
    foreach($dirs as $dir) {
        $day=$dir['name']??'';
        if (($dir['type']??'')!=='dir'||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$day)) continue;
        [$y,$m,$d]=array_map('intval',explode('-',$day)); if(!checkdate($m,$d,$y)) continue;
        foreach(github_json('reports/'.$day) as $file) {
            $name=$file['name']??'';
            if (($file['type']??'')!=='file'||!preg_match('/^[\p{L}0-9_-]+\.json$/uD',$name)||($file['size']??0)>500000) continue;
            $key=$day.'/'.$name;
            $check=$pdo->prepare('SELECT id FROM audit_reports WHERE report_key=?'); $check->execute([$key]); if($check->fetchColumn()) continue;
            $blob=github_json('reports/'.$day.'/'.rawurlencode($name));
            $raw=base64_decode(preg_replace('/\s+/','',$blob['content']??''),true);
            if($raw===false) throw new RuntimeException('Invalid report encoding');
            $p=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
            $code=$p['store_code']??array_search($p['store']??'', $stores,true);
            $score=$p['score']??null; $n=$p['photos_analyzed']??$p['photos_reviewed']??null;
            if(!is_string($code)||!isset($stores[$code])||($p['date']??'')!==$day||($p['status']??'')!=='completed'||!is_int($n)||$n<0||$n>10000||($score!==null&&(!is_numeric($score)||$score<0||$score>100))) { fwrite(STDERR,"Skipped invalid report: $key\n"); continue; }
            $insert->execute([$key,$code,$day,$score,$n,$raw]); $count+=$insert->rowCount();
        }
    }
    echo "Imported: $count\n";
} catch(Throwable $e) { fwrite(STDERR,"Audit import failed: ".$e->getMessage()."\n"); exit(1); }
