<?php
require __DIR__.'/bootstrap.php';
$store = $_GET['store'] ?? '';
if (!is_string($store) || ($store !== '' && !isset($stores[$store]))) $store='';
$period = $_GET['period'] ?? 'week';
$days = ['week'=>7,'month'=>30,'all'=>0];
if (!is_string($period) || !isset($days[$period])) $period='week';
$where = $store === '' ? "store_code <> 'TEST'" : 'store_code = ?';
$args = $store === '' ? [] : [$store];
if ($days[$period]) { $where .= ' AND audit_date >= ?'; $args[] = (new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow')))->modify('-'.($days[$period]-1).' days')->format('Y-m-d'); }
$q=$pdo->prepare("SELECT * FROM audit_reports WHERE $where ORDER BY audit_date DESC,id DESC LIMIT 500"); $q->execute($args); $rows=$q->fetchAll();
$latest=[]; foreach($rows as $r) if(!isset($latest[$r['store_code']])) $latest[$r['store_code']]=$r;
$scores=array_filter(array_column($latest,'score'),fn($x)=>$x!==null);
?><!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Pivland Audit</title><link rel="stylesheet" href="style.css"></head><body><main>
<header><div><small>КОНТРОЛЬ МАГАЗИНОВ</small><h1>Pivland Audit</h1></div><a href="/">На главную отчётов</a></header><nav><a class="active" href="index.php">Обзор проверок</a><a href="settings.php">Правила ИИ</a><a href="stock.php">Остатки товаров</a></nav>
<form method="get"><select name="store"><option value="">Вся сеть</option><?php foreach($stores as $k=>$v): ?><option value="<?=h($k)?>" <?=$store===$k?'selected':''?>><?=h($v)?></option><?php endforeach ?></select><select name="period"><?php foreach(['week'=>'Неделя','month'=>'Месяц','all'=>'Весь период'] as $k=>$v): ?><option value="<?=h($k)?>" <?=$period===$k?'selected':''?>><?=h($v)?></option><?php endforeach ?></select><button>Показать</button></form>
<div class="metrics"><section><small>Средняя последняя оценка</small><strong><?=count($scores)?h(number_format(array_sum($scores)/count($scores),1)):'—'?></strong></section><section><small>Проверено магазинов</small><strong><?=count($latest)?></strong></section><section><small>Отчётов (до 500)</small><strong><?=count($rows)?></strong></section></div>
<p class="notice">Оценки предварительные. Не используются для штрафов.</p>
<h2>Магазины</h2><div class="stores"><?php foreach($stores as $k=>$v): if($k==='TEST' && $store!=='TEST') continue; $r=$latest[$k]??null; ?><a class="tile" href="?store=<?=rawurlencode($k)?>&period=<?=h($period)?>"><b><?=h($v)?></b><strong><?=h($r['score']??'—')?></strong><small><?=h($r['audit_date']??'Нет проверки')?></small></a><?php endforeach ?></div>
<h2>История проверок</h2><?php if(!$rows): ?><section>За выбранный период отчётов нет.</section><?php endif ?>
<?php foreach($rows as $r): $p=json_decode($r['payload'],true)?:[]; ?><details><summary><?=h($stores[$r['store_code']]??$r['store_code'])?> · <?=h($r['audit_date'])?> · <?=h($r['score']??'—')?> баллов · <?=h($r['photos_reviewed'])?> фото</summary><p><?=h($p['summary']??'')?></p><?php if(!empty($p['categories'])): ?><h3>Оценки по категориям</h3><?php foreach($p['categories'] as $c): if(is_array($c)&&isset($c[0],$c[1])): ?><div class="scoreline"><span><?=h($c[0])?></span><meter min="0" max="100" value="<?=h($c[1])?>"></meter><b><?=h($c[1])?>/100</b></div><?php endif; endforeach; endif ?>
<?php foreach(['management_advice'=>'Советы руководству','management_notes'=>'Руководству (исходные заметки)','limitations'=>'Ограничения анализа'] as $field=>$label): if(!empty($p[$field])): ?><h3><?=h($label)?></h3><?php foreach(($field==='management_advice'?array_slice($p[$field],0,2):$p[$field]) as $note): ?><p><?=h($note)?></p><?php endforeach; endif; endforeach ?>
<?php foreach(($p['photos']??[]) as $photo): $name=$photo['file']??''; $url=photo_url($name); if(!$url && $r['store_code']==='00ПБ' && $r['audit_date']==='2026-12-12' && preg_match('/^photo_2026-12-12_01-54-\d{2}\.jpg$/D',$name)) $url='https://raw.githubusercontent.com/mrShmagen/Audit/main/'.rawurlencode($name); ?><article><p><?=h($photo['observation']??'')?></p><?php if($url): ?><a href="<?=h($url)?>" target="_blank" rel="noopener"><img loading="lazy" src="<?=h($url)?>" alt="Фото проверки"></a><?php endif ?></article><?php endforeach ?>
<?php foreach(($p['findings']??[]) as $f): ?><article><b><?=h($f['category']??'Замечание')?></b><p><?=h($f['observation']??'')?></p><p><?=h($f['action']??'')?></p><small><?=h($f['responsibility']??'')?> · <?=h($f['priority']??'')?></small><?php $url=photo_url($f['photo']??''); if($url): ?><a href="<?=h($url)?>" target="_blank" rel="noopener"><img loading="lazy" src="<?=h($url)?>" alt="Фото замечания"></a><?php endif ?></article><?php endforeach ?></details><?php endforeach ?>
</main></body></html>