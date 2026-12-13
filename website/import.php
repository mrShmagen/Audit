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

function sync_audit_memory(PDO $pdo, array $stores, array $config): void {
    $token=$config['github_memory_token']??'';
    if (!is_string($token)||$token==='') { echo "Memory sync: token not configured\n"; return; }
    $q=$pdo->query('SELECT store_code,payload,approved,updated_at FROM audit_passports');
    $passports=[];
    foreach($q as $r) {
        if (!isset($stores[$r['store_code']])) continue;
        $p=json_decode($r['payload'],true,512,JSON_THROW_ON_ERROR);
        $zones=[];
        foreach(($p['zone_rows']??[]) as $z) {
            if (!is_string($z['name']??null)||!is_int($z['count']??null)||!is_int($z['views']??null)||$z['count']<1||$z['count']>100||$z['views']<1||$z['views']>100) throw new RuntimeException('Invalid passport zone');
            $zones[]=['name'=>$z['name'],'count'=>$z['count'],'views'=>$z['views'],'description'=>(string)($z['description']??'')];
        }
        $passports[$r['store_code']]=['approved'=>(bool)$r['approved'],'updated_at'=>$r['updated_at'],'zone_rows'=>$zones,'reminder'=>$p['reminder']??null,'initial'=>$p['initial']??null,'final'=>$p['final']??null];
    }
    $rules=$pdo->query('SELECT scope_code,allowed_text,forbidden_text,exceptions_text,examples_text,updated_at FROM audit_rules ORDER BY scope_code')->fetchAll();
    $payload=json_encode(['schema_version'=>1,'timezone'=>'Europe/Moscow','passports'=>$passports,'rules'=>$rules],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
    $url='https://api.github.com/repos/mrShmagen/Audit/contents/memory/stores.json';
    $request=function(string $method, ?array $body=null) use($url,$token): array {
        $opts=['method'=>$method,'header'=>"User-Agent: PivlandAudit\r\nAccept: application/vnd.github+json\r\nAuthorization: Bearer ".$token."\r\nContent-Type: application/json\r\n",'timeout'=>30,'ignore_errors'=>true,'follow_location'=>0];
        if($body!==null) $opts['content']=json_encode($body,JSON_THROW_ON_ERROR);
        $raw=@file_get_contents($url,false,stream_context_create(['http'=>$opts]));
        preg_match('~^HTTP/\S+ (\d{3})~',$http_response_header[0]??'',$m);
        return [(int)($m[1]??0),$raw===false?[]:(json_decode($raw,true)??[])];
    };
    [$status,$old]=$request('GET');
    if($status===200 && base64_decode($old['content']??'')===$payload){echo "Memory unchanged\n";return;}
    if(!in_array($status,[200,404],true)) throw new RuntimeException('Memory GET HTTP '.$status);
    $body=['message'=>'Sync store audit memory','content'=>base64_encode($payload)];
    if($status===200) $body['sha']=$old['sha'];
    [$status]=$request('PUT',$body);
    if(!in_array($status,[200,201],true)) throw new RuntimeException('Memory PUT HTTP '.$status);
    echo "Memory synced\n";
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

try { sync_audit_memory($pdo,$stores,$config); } catch(Throwable $e) { fwrite(STDERR,"Memory sync failed: ".$e->getMessage()."\n"); exit(1); }
