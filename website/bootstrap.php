<?php
declare(strict_types=1);
$configPath = getenv('PIVLAND_AUDIT_CONFIG') ?: dirname($_SERVER['DOCUMENT_ROOT'] ?? __DIR__) . '/audit-private.php';
if (!is_file($configPath)) { http_response_code(503); exit('Audit: требуется настройка подключения и авторизации.'); }
$config = require $configPath;
if (PHP_SAPI !== 'cli') {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if (!isset($config['authorize']) || !is_callable($config['authorize']) || !$config['authorize']($_SESSION)) {
        http_response_code(403); exit('Войдите на report.pivland.ru под разрешенной учетной записью.');
    }
    header('Cache-Control: no-store');
}
$pdo = new PDO($config['dsn'], $config['user'], $config['password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function photo_url(string $path): string {
    if (!preg_match('~^stores/(?:TEST|00П[123Б]|00PG|00P[57])/\d{4}-\d{2}-\d{2}/[-_0-9A-Za-z]+\.jpg$~uD',$path)) return '';
    return 'https://raw.githubusercontent.com/mrShmagen/Audit/main/'.implode('/',array_map('rawurlencode',explode('/',$path)));
}
$stores=['00П1'=>'Гурзуфская','00П2'=>'Киевская','00П3'=>'Астраханская','00ПБ'=>'Богдановка','00PG'=>'Грэс','00P5'=>'Заречное','00P7'=>'Никанорова','TEST'=>'Тестовый магазин'];
