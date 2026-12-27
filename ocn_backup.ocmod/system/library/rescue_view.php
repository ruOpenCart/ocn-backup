<?php
declare(strict_types=1);

namespace OcnBackup;

require_once __DIR__.'/transfer.php';
require_once __DIR__.'/notice.php';

/** Authenticated branch of recover.php. Only the console operator can supply a receipt or destination. */
final class RescueView {
    public static function render(string $action, string $lang, string $csrf): void {
        $ru = $lang === 'ru';
        $t = static fn(string $a, string $b): string => $ru ? $a : $b;
        $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $fields = static function (string $action) use ($lang, $csrf, $e): void {
            foreach (compact('action','lang','csrf') as $name => $v) {
                echo '<input type="hidden" name="',$name,'" value="',$e($v),'">';
            }
        };
        $receipt = ['id'=>(string)getenv('OCN_RESCUE_ID'), 'sha256'=>(string)getenv('OCN_RESCUE_SHA256')];
        $filter = '';
        $error = '';
        try {
            if (isset($_SESSION['result'])) {
                $result = $_SESSION['result'];
            } elseif ($action === 'apply') {
                Transfer::check(isset($_SESSION['pending']) && ($_POST['tested'] ?? '') === '1','confirmation');
                $request = $_SESSION['pending'];
                unset($_SESSION['pending'], $_SESSION['review']);
                // A failed write also consumes this session's single attempt.
                $_SESSION['attempted'] = true;
                $result = $_SESSION['result'] = (new Transfer())->run($request + ['tested'=>true], true);
            } elseif (empty($_SESSION['attempted'])) {
                if ($action !== 'status') unset($_SESSION['pending'], $_SESSION['review']);
                if ($action === 'preview') {
                    $mode = $_POST['mode'] ?? '';
                    Transfer::check(in_array($mode, ['move','select'], true), 'mode');
                    $request = $receipt + compact('mode');
                    if ($mode === 'move') {
                        $request['url'] = $_POST['url'] ?? '';
                        Transfer::check(is_string($request['url']) && str_starts_with($request['url'], 'https://'), 'url');
                    } else {
                        foreach (['tables','files'] as $key) {
                            $raw = $_POST[$key] ?? '';
                            Transfer::check(is_string($raw) && strlen($raw) <= 65536, 'selection');
                            $request[$key] = array_values(array_unique(preg_split('/\r?\n/', $raw, -1, PREG_SPLIT_NO_EMPTY)));
                        }
                    }
                    $plan = (new Transfer())->run($request, false);
                    $_SESSION['review'] = $plan;
                    if ($plan['ready']) $_SESSION['pending'] = $request + ['confirm'=>$plan['confirm']];
                } elseif (isset($_SESSION['review']) && $action === 'status') {
                    $plan = $_SESSION['review'];
                } else {
                    Transfer::check(in_array($action, ['status','search','back'], true), 'action');
                    $term = $_POST['filter'] ?? '';
                    Transfer::check(is_string($term) && strlen($term) <= 256, 'filter');
                    $filter = $term;
                    $catalog = (new Transfer())->catalog($receipt['id'], $receipt['sha256'], $filter);
                }
            } else throw new TransferFailure('attempted');
        } catch (\Throwable $failure) {
            http_response_code(409);
            $error = $failure instanceof TransferFailure ? $failure->getMessage() : 'verification';
        }
        $step = isset($result) ? 3 : (isset($plan) ? 2 : 1);
        $title = $t('Восстановление на новом сервере','Restore on a new server');
        ?>
<!doctype html>
<html lang="<?= $lang ?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $title ?> · OCN Backup</title>
<style>
:root{color-scheme:light dark;--bg:#eff4f8;--ink:#18314c;--panel:white;--line:#cbd8e5;--hint:#50677c;--warn:#fff2db;--blue:#056fb2}
@media(prefers-color-scheme:dark){:root{--bg:#101b25;--ink:#e1ecf6;--panel:#192838;--line:#395269;--hint:#bacad7;--warn:#44301a;--blue:#086ca5}}
*{box-sizing:border-box}body{font:15px/1.52 system-ui,sans-serif;background:var(--bg);color:var(--ink);margin:0 auto;padding:24px;max-width:1020px;overflow-wrap:anywhere}
header,nav,.row{display:flex;gap:12px;align-items:center;flex-wrap:wrap}header strong{margin-right:auto}a{color:inherit}
button,input,textarea{font:inherit;padding:9px 14px;border:1px solid var(--line);border-radius:8px;background:var(--panel);color:inherit}button{cursor:pointer;font-weight:600}button.primary,nav b{background:var(--blue);color:white;border-color:var(--blue)}
aside,article,section,nav>*{padding:18px;border-radius:12px}article,section{background:var(--panel);border:1px solid var(--line);margin:14px 0}aside{background:var(--warn);font-size:14px;margin:14px 0}
nav>*{flex:auto;background:var(--panel);padding:12px 16px}h1{line-height:1.22;font-size:clamp(23px,4vw,32px)}h2{font-size:19px;margin:0 0 8px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(350px,100%),1fr));gap:15px}
p,small{color:var(--hint)}p{margin:8px 0 12px}textarea,input:not([type=checkbox]){display:block;width:100%;margin:6px 0 12px}
.row input:not([type=checkbox]){flex:1;margin:0;min-width:120px}label{display:block;margin-bottom:12px}details{margin-top:14px}summary{cursor:pointer}ul{max-height:225px;overflow:auto;padding-left:22px}
table{width:100%;border-collapse:collapse}td{padding:8px;border-bottom:1px solid var(--line)}td:last-child{text-align:right}code{font-size:13px}
</style>
<header><strong>OCN Backup &nbsp; / &nbsp; <?= $t('Автономный мастер','Offline wizard') ?></strong>
<a href="/?lang=ru">RU</a><a href="/?lang=en">EN</a>
<form method="post"><?php $fields('close') ?><button><?= $t('Завершить сеанс','End session') ?></button></form></header>
<h1><?= $title ?></h1>
<nav><?php foreach ([$t('Состав копии','Contents'),$t('Предпросмотр','Review'),$t('Результат','Result')] as $i=>$label) {
    $tag = $step === $i+1 ? 'b' : 'span';
    echo "<$tag>",$i+1,' · ',$label,"</$tag>";
} ?></nav>
<aside><?= $e(Notice::text($lang)) ?></aside>
<?php if ($error) { ?>
<section><h2><?= $t('Операция остановлена','Operation stopped') ?> · <?= $e($error) ?></h2>
<p><?= $t('Проверьте квитанцию, файлы, пути и права новой базы. После попытки записи используйте новую пустую цель и новый сеанс.','Check the receipt, files, paths and database grants. After an attempted write, use a fresh target and session.') ?></p>
<?php if (empty($_SESSION['attempted'])) { ?><form method="post"><?php $fields('back') ?><button><?= $t('К составу','Contents') ?></button></form><?php } ?></section>
<?php } elseif (isset($result)) { ?>
<section><h2><?= $t('Данные восстановлены','Data restored') ?></h2>
<?= $t('Таблицы','Tables') ?> · <?= is_array($result['tables']) ? count($result['tables']) : $result['tables'] ?> &nbsp; <?= $t('Файлы','Files') ?> · <?= $result['files'] ?>
<p><?= $t('PHP магазина не запускался. Трафик не переключён. Завершите сеанс, отключите временный инструмент и проверьте файлы, новые заказы и настройки интеграций на изолированной площадке.','Store PHP was not executed. Traffic was not switched. End this session, disable the temporary tool and check files, recent orders and integration settings offline.') ?></p></section>
<?php } elseif (isset($plan)) { ?>
<section><h2><?= $plan['ready'] ? $t('Цель свободна','Target is empty') : $t('Проверьте конфликты','Resolve conflicts') ?></h2>
<table><?php foreach ([
    $t('Каталог','Directory')=>$plan['target'], $t('База','Database')=>$plan['database'] ?? '—',
    'OpenCart'=>$plan['opencart'], 'URL'=>$plan['replace']['HTTP_SERVER'] ?? '—',
    $t('Добавить таблицы','Tables to add')=>$plan['tables'], $t('Зависимости','Dependencies')=>$plan['dependencies'],
    $t('Добавить файлы','Files to add')=>$plan['files'], $t('Объём файлов, байт','File bytes')=>$plan['file_bytes'],
    $t('Пропуск строк','Rows skipped')=>$plan['skipped_rows'], $t('Конфликты','Conflicts')=>array_merge($plan['conflicts'],$plan['missing'])
] as $label=>$value) { if ($value === [] || $value === '—') continue; ?>
<tr><td><?= $label ?></td><td><?= $e(is_array($value) ? implode(', ', $value) : $value) ?></td></tr><?php } ?></table>
<?php if (isset($plan['add_tables'])) { ?>
<details><summary><?= $t('Строки, объём и SHA-256','Rows, size and SHA-256') ?></summary>
<?php foreach ($plan['add_tables'] + $plan['add_files'] as $name=>$info) { ?>
<p><?= $e($name) ?> · <?= isset($info['rows']) ? $info['rows'].$t(' строк',' rows') : $info['bytes'].$t(' байт',' bytes') ?><br><code><?= $e($info['sha256']) ?></code></p>
<?php } ?></details><?php } ?>
<p><?= $t('Проверьте связи без внешних ключей вручную. После переключения можно потерять новые заказы и файлы. Перенос создаёт два новых config.php.','Check relations without foreign keys manually. Switching can lose recent orders and files. Migration generates two new config.php files.') ?></p>
<form method="post"><?php $fields('back') ?><button><?= $t('Изменить выбор','Edit selection') ?></button></form></section>
<?php if ($plan['ready']) { ?><section><form method="post"><?php $fields('apply') ?>
<label><input type="checkbox" name="tested" value="1" required> <?= $t('Я проверил процедуру на тестовом магазине, сохранил независимую копию и понимаю последствия.','I tested this on a staging store, kept an independent backup and understand the risks.') ?></label>
<button class="primary"><?= $t('Восстановить в пустую цель','Restore to the empty target') ?></button></form></section><?php } ?>
<?php } else { ?>
<section><h2><?= $t('Квитанция проверена','Receipt verified') ?> · <?= $catalog['table_count'] ?> <?= $t('таблиц','tables') ?> · <?= $catalog['file_count'] ?> <?= $t('файлов','files') ?></h2>
<form class="row" method="post"><?php $fields('search') ?><input name="filter" aria-label="<?= $t('Поиск','Search') ?>" value="<?= $e($filter) ?>" placeholder="<?= $t('Часть пути или имени таблицы','Part of a path or table name') ?>"><button><?= $t('Найти','Search') ?></button></form>
<div class="grid"><?php foreach (['tables'=>$t('Таблицы · строки','Tables · rows'),'files'=>$t('Файлы · байты','Files · bytes')] as $key=>$label) { ?>
<details <?= $filter !== '' ? 'open' : '' ?>><summary><?= $label ?> (<?= $t('до 100','up to 100') ?>)</summary><ul><?php foreach ($catalog[$key] as $name=>$count) echo '<li>',$e($name),' · ',$count,'</li>'; ?></ul></details>
<?php } ?></div></section>
<div class="grid">
<article><h2><?= $t('Выборочное восстановление','Selective restore') ?></h2>
<form method="post"><?php $fields('preview') ?><input type="hidden" name="mode" value="select">
<label><?= $t('Таблицы по одной на строку','One table per line') ?><textarea rows="2" name="tables" placeholder="oc_product"></textarea></label>
<label><?= $t('Пути по одному на строку','One path per line') ?><textarea rows="2" name="files" placeholder="web/index.php"></textarea></label>
<button class="primary"><?= $t('Сверить выбор','Review selection') ?></button></form></article>
<article><h2><?= $t('Перенос магазина','Store migration') ?></h2>
<p><?= $t('Для полной копии с одного магазина. Сначала откройте зашифрованный архив на изолированном сервере. Ключ передайте отдельно.','Requires a full single-store backup. Open the encrypted archive on an isolated server first. Deliver the key separately.') ?></p>
<form method="post"><?php $fields('preview') ?><input type="hidden" name="mode" value="move">
<label><?= $t('Новый адрес HTTPS','New HTTPS address') ?><input type="url" name="url" placeholder="https://shop.example.test/" required></label>
<button class="primary"><?= $t('Проверить перенос','Review migration') ?></button></form></article>
</div><?php } ?>
<small><?= $t('Доступ только с этого компьютера. Сеанс действует 15 минут с запуска.','Local access only. Session expires 15 minutes after launch.') ?></small></html>
<?php
    }
}
