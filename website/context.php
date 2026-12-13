<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
function context_response(int $status,array $data): void {
    http_response_code($status);
    echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
    exit;
}
if(($_SERVER['REQUEST_METHOD']??'')!=='GET'){header('Allow: GET');context_response(405,['error'=>'method_not_allowed']);}
$store=$_GET['store']??'';
if(!is_string($store)||!isset($stores[$store]))context_response(400,['error'=>'invalid_store']);
try {
    $q=$pdo->prepare('SELECT payload,approved,updated_at FROM audit_passports WHERE store_code=?');
    $q->execute([$store]);$r=$q->fetch();
    if(!$r)context_response(404,['error'=>'passport_missing']);
    $p=json_decode($r['payload'],true,512,JSON_THROW_ON_ERROR);
    if(!is_array($p)||!isset($p['zone_rows'])||!is_array($p['zone_rows'])||!$p['zone_rows'])context_response(409,['error'=>'passport_incomplete']);
    $total=0;
    foreach($p['zone_rows'] as $z){
        if(!is_array($z)||!is_string($z['name']??null)||trim($z['name'])===''||!is_int($z['count']??null)||!is_int($z['views']??null)||$z['count']<1||$z['count']>100||$z['views']<1||$z['views']>100)context_response(409,['error'=>'invalid_zone']);
        $total+=$z['count']*$z['views'];
    }
    $q=$pdo->prepare('SELECT scope_code,allowed_text,forbidden_text,exceptions_text,examples_text,updated_at FROM audit_rules WHERE scope_code IN (?,?) ORDER BY scope_code');
    $q->execute(['ALL',$store]);$rules=$q->fetchAll();
    context_response(200,['schema_version'=>1,'store_code'=>$store,'store_name'=>$stores[$store],'approved'=>(bool)$r['approved'],'passport_updated_at'=>$r['updated_at'],'required_photos'=>$total,'passport'=>$p,'rules'=>$rules,'timezone'=>'Europe/Moscow']);
} catch(Throwable $e){error_log('Audit context export failed');context_response(503,['error'=>'context_unavailable']);}
