<?php
declare(strict_types=1);

namespace OcnBackup;

require_once __DIR__ . '/notice.php';

final class RecoveryView {
    public static function render(array $state, string $csrf, string $lang, string $error = ''): void {
        $ru = str_starts_with(strtolower($lang), 'ru');
        $t = static fn(string $rus, string $eng): string => $ru ? $rus : $eng;
        $e = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $number = static fn(int|float $value, int $precision = 0): string =>
            number_format($value, $precision, $t(',', '.'), $t(' ', ','));
        $fields = static function (string $action) use ($csrf, $lang, $e): void {
            foreach (compact('action', 'lang', 'csrf') as $name => $value) {
                echo '<input type="hidden" name="', $name, '" value="', $e($value), '">';
            }
        };

        $phase = $state['phase'] ?? 'login';
        $title = $t('Аварийное восстановление', 'Emergency recovery');
        [$status, $heading, $description, $action, $button] = match ($phase) {
            'ready' => [
                $t('Готово к проверке', 'Ready for review'),
                $t('Пробное восстановление', 'Trial restore'),
                $t('Сначала восстановите копию в отдельную базу и каталог. Рабочий магазин останется без изменений.',
                    'Restore the backup to a separate database and directory first. Your live store will remain unchanged.'),
                'rehearse', $t('Начать проверку', 'Run trial restore')
            ],
            'failed' => [
                $t('Сбой', 'Failed'),
                $t('Повторите проверку', 'Retry the trial restore'),
                $t('Проверьте доступность базы, целостность копии и свободное место. До успешной проверки переключение недоступно.',
                    'Check database access, backup integrity and free space. Switching is disabled until a trial succeeds.'),
                'rehearse', $t('Повторить проверку', 'Retry trial restore')
            ],
            'tested' => [
                $t('Проверка пройдена', 'Trial passed'),
                $t('Переключение магазина', 'Switch the live store'),
                $t('Пробное восстановление завершено. Сверьте изменения и сохраните новые заказы отдельно до переключения.',
                    'The trial restore succeeded. Review the changes and save new orders separately before switching.'),
                'activate', $t('Переключить магазин', 'Switch store')
            ],
            'active' => [
                $t('Копия активна', 'Backup active'),
                $t('Магазин переключён', 'Store switched'),
                $t('Проверьте витрину, вход в админку и оформление заказа. При необходимости верните состояние до переключения.',
                    'Check the storefront, admin sign-in and checkout. If needed, return to the state before the switch.'),
                'rollback', $t('Вернуть прежнее состояние', 'Roll back store')
            ],
            'switching' => [
                $t('Требуется действие', 'Action required'),
                $t('Незавершённое переключение', 'Incomplete switch'),
                $t('Восстановите согласованное состояние до повторного запуска магазина. Оставьте режим обслуживания включённым.',
                    'Recover a consistent state before reopening the store. Keep maintenance mode enabled.'),
                'recover', $t('Восстановить состояние', 'Recover state')
            ],
            'rolled_back' => [
                $t('Откат завершён', 'Rollback complete'),
                $t('Прежнее состояние восстановлено', 'Previous state restored'),
                $t('Проверьте работу магазина и завершите сеанс восстановления.', 'Check the store and close this recovery session.'),
                '', ''
            ],
            default => [
                '', $t('Доступ к восстановлению', 'Recovery access'),
                $t('Введите ключ доступа к этому сеансу восстановления.', 'Enter the access key for this recovery session.'),
                'login', $t('Продолжить', 'Continue')
            ]
        };
        $login = $action === 'login';
        if (!$login) {
            $orders = (int)$state['newOrders'];
            $bytes = max(0, (int)$state['bytes']);
            $power = min(4, (int)floor(log(max(1, $bytes), 1024)));
            $unit = explode(' ', $t('Б КиБ МиБ ГиБ ТиБ', 'B KiB MiB GiB TiB'))[$power];
            $size = $number($bytes / 1024 ** $power, $power ? 1 : 0) . ' ' . $unit;
            $timestamp = strtotime((string)$state['completed']);
            $date = $timestamp === false ? '—' : gmdate($t('d.m.Y, H:i', 'd M Y, H:i'), $timestamp) . ' UTC';
        }
        ?>
<!doctype html>
<html lang="<?= $t('ru', 'en') ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="same-origin">
<title><?= $title ?> · OCN Backup</title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#f2f5f9;color:#172c46;font:15px/1.5 system-ui,sans-serif}
header{background:#122c49;color:#fff}
.wrap{width:min(1080px,92%);margin:auto}
header .wrap,.line,.brand,.status,.actions{display:flex;align-items:center;gap:12px}
header .wrap,.line{justify-content:space-between;flex-wrap:wrap}
header .wrap{padding:17px 0;color:#cfdfef;font-size:14px}
.brand{font-weight:700;color:#fff;font-size:18px;letter-spacing:-.4px}
.mark{position:relative;width:33px;height:33px;background:#236de7;border-radius:10px}
.mark:before,.mark:after{content:"";position:absolute;left:8px;right:8px;border:2px solid white;border-radius:50%;height:5px;top:7px}
.mark:after{top:13px;height:10px;border-top:0;border-radius:0 0 50% 50%}
main.wrap{padding:38px 0}
h1,h2,p,dl,dd{margin:0}
h1{font-size:clamp(24px,3vw,32px);letter-spacing:-.8px;line-height:1.22}
h2{font-size:18px;letter-spacing:-.3px}
p,dt,small{color:#52677e}
p{margin:10px 0 24px;max-width:78ch}
small{font-size:13px}
.status{font-size:13px;font-weight:650;color:#08745b;background:#d9f3e9;border-radius:24px;padding:7px 14px;gap:8px}
.status:before{content:"";width:7px;height:7px;background:currentColor;border-radius:50%}
.status.warn{background:#ffedd1;color:#924b10}
.grid{display:grid;grid-template-columns:1.35fr 1fr;gap:20px;align-items:start}
section{background:white;border:1px solid #dce4ed;border-radius:16px;box-shadow:0 4px 14px #17365906;padding:26px;min-width:0}
.stats{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;padding:18px 0;margin:18px 0;border-block:1px solid #e3eaf2}
dt{font-size:14px}
dd{font-variant-numeric:tabular-nums;font-weight:650}
.stats dd{font-size:clamp(17px,2vw,23px);margin-top:3px}
.rows div{display:flex;justify-content:space-between;align-items:baseline;gap:12px;margin-top:12px}
.rows dd{text-align:right}
details{margin-top:18px}
summary{cursor:pointer;color:#145dbf;font-weight:600}
ul{padding:12px 16px;background:#f4f7fb;border-radius:10px;max-height:170px;overflow:auto;list-style:none;font:13px/1.8 monospace;overflow-wrap:anywhere}
.notice{background:#fff4de;color:#7b450d;padding:14px 16px;border-radius:10px;font-size:14px;margin:16px 0}
.alert{background:#fce6e6;color:#942529;margin:0 0 20px}
label{display:block;font-size:14px;font-weight:560}
input:not([type=checkbox]){font:inherit;border:1px solid #adbdd0;border-radius:8px;width:100%;padding:10px 12px;margin:8px 0 0}
.accept{display:flex;gap:10px;margin-top:16px;font-weight:450;cursor:pointer}
input[type=checkbox]{width:17px;height:17px;flex:none;accent-color:#185cc9;margin:2px 0 0}
.actions{margin-top:24px;flex-wrap:wrap}
button{font:inherit;font-weight:620;border:1px solid transparent;border-radius:9px;padding:11px 20px;color:white;background:#175ecb;cursor:pointer}
button:hover{background:#10499f}
.secondary{background:white;border-color:#cbd6e3;color:#2b4665}
.secondary:hover{background:#e8eff6}
.danger{background:#b93537}
.danger:hover{background:#972124}
:focus-visible{outline:3px solid #3893f0;outline-offset:3px}
.login{max-width:460px;margin:6vh auto;padding:32px}
.login h1{font-size:24px}
.login button{width:100%;margin-top:20px}
@media(max-width:800px){.grid{grid-template-columns:1fr}main.wrap{padding:22px 0}section,.login{padding:20px}.actions form,.actions button{width:100%}.stats{gap:6px}.stats dd{font-size:16px}}
</style>
</head>
<body>
<header>
  <div class="wrap">
    <div class="brand"><span class="mark" aria-hidden="true"></span>OCN Backup</div>
    <span><?= $title ?></span>
  </div>
</header>
<main class="wrap">
  <?php if ($error !== ''): ?>
    <div class="notice alert" role="alert"><?= $t('Не удалось выполнить действие. Проверьте доступ и состояние восстановления.', 'Action failed. Check your access and recovery status.') ?></div>
  <?php endif; ?>
  <?php if ($login): ?>
    <section class="login">
      <h1><?= $heading ?></h1>
      <p><?= $description ?></p>
      <form action="/" method="post" autocomplete="off">
        <?php $fields('login'); ?>
        <label for="key"><?= $t('Ключ доступа', 'Access key') ?></label>
        <input id="key" type="password" name="key" required autocomplete="off">
        <button type="submit"><?= $button ?></button>
      </form>
    </section>
  <?php else: ?>
    <div class="line">
      <h1><?= $heading ?></h1>
      <span class="status<?= in_array($phase, ['failed', 'switching'], true) ? ' warn' : '' ?>"><?= $status ?></span>
    </div>
    <p><?= $description ?></p>
    <?php if (in_array($action, ['rehearse','activate','rollback'], true)): ?>
      <aside class="notice" role="note"><?= $e(Notice::text($lang)) ?></aside>
    <?php endif; ?>
    <div class="grid">
      <section>
        <div class="line">
          <h2><?= $t('Резервная копия', 'Backup') ?></h2>
          <small><?= $date ?></small>
        </div>
        <dl class="stats">
          <div><dt><?= $t('Таблицы', 'Tables') ?></dt><dd><?= $number($state['tables']) ?></dd></div>
          <div><dt><?= $t('Файлы', 'Files') ?></dt><dd><?= $number($state['files']) ?></dd></div>
          <div><dt><?= $t('Размер', 'Size') ?></dt><dd><?= $size ?></dd></div>
        </dl>
        <dl class="rows">
          <div><dt><?= $t('Версия OCN Backup', 'OCN Backup version') ?></dt><dd><?= $e($state['version']) ?></dd></div>
          <div><dt><?= $t('Копия перед переключением', 'Pre-switch backup') ?></dt><dd><?= $state['checkpoint'] ? $t('Создана', 'Created') : $t('Нет', 'None') ?></dd></div>
          <?php if ($state['seconds'] > 0): ?>
            <div><dt><?= $t('Время выполнения', 'Elapsed time') ?></dt><dd><?= $number($state['seconds'], 2) . $t(' с', ' s') ?></dd></div>
          <?php endif; ?>
        </dl>
      </section>
      <section>
        <h2><?= $t('Различия с магазином', 'Store differences') ?></h2>
        <dl class="rows">
          <div><dt><?= $t('Изменения схемы БД', 'Database schema changes') ?></dt><dd><?= $number($state['schemaChanges']) ?></dd></div>
          <div><dt><?= $t('Изменения файлов', 'File changes') ?></dt><dd><?= $number($state['fileChanges']) ?></dd></div>
          <div><dt><?= $t('Новые заказы', 'New orders') ?></dt><dd><?= $number($orders) ?></dd></div>
        </dl>
        <?php if ($state['sample']): ?>
          <details>
            <summary><?= $t('Примеры различий', 'Sample differences') ?></summary>
            <ul>
              <?php foreach ($state['sample'] as $item): ?>
                <li><?= $e($item) ?></li>
              <?php endforeach; ?>
            </ul>
          </details>
        <?php endif; ?>
      </section>
    </div>
    <?php if ($action !== ''): ?>
      <form action="/" method="post" id="operation" autocomplete="off">
        <?php $fields($action); ?>
        <?php if ($action === 'activate'): ?>
          <div class="notice"><?= $t('Переключение заменит текущие данные магазина. Новые заказы и другие изменения после создания копии будут потеряны.', 'Switching replaces the current store data. New orders and other changes made after the backup will be lost.') ?></div>
          <label for="confirm"><?= $t('Введите точное число новых заказов', 'Enter the exact number of new orders') ?></label>
          <input id="confirm" name="confirm" type="text" inputmode="numeric" required pattern="<?= $orders ?>" title="<?= $orders ?>" autocomplete="off">
          <label class="accept"><input type="checkbox" name="accept" value="1" required><?= $t('Я понимаю последствия и подтверждаю замену данных магазина.', 'I understand the consequences and confirm replacement of the store data.') ?></label>
        <?php elseif ($action === 'rollback'): ?>
          <div class="notice"><?= $t('При откате будут потеряны заказы и изменения, сделанные после переключения. Сохраните их отдельно.', 'Rolling back discards orders and changes made since the switch. Save them separately first.') ?></div>
          <label class="accept"><input type="checkbox" name="accept" value="1" required><?= $t('Подтверждаю откат с потерей этих изменений.', 'I confirm rollback and the loss of these changes.') ?></label>
        <?php endif; ?>
        <?php if (in_array($action, ['activate','rollback'], true)): ?>
          <label class="accept"><input type="checkbox" name="tested" value="1" required><?= $t('Я проверил процедуру на тестовом магазине и понимаю последствия.', 'I have tested this procedure on a test store and understand the consequences.') ?></label>
        <?php endif; ?>
      </form>
    <?php endif; ?>
    <div class="actions">
      <?php if ($action !== ''): ?>
        <button form="operation" type="submit" class="<?= in_array($action, ['activate', 'rollback'], true) ? 'danger' : '' ?>"><?= $button ?></button>
      <?php endif; ?>
      <?php if ($phase !== 'switching'): ?>
        <form action="/" method="post">
          <?php $fields('close'); ?>
          <button type="submit" class="<?= $action ? 'secondary' : '' ?>"><?= $t('Завершить сеанс', 'Close session') ?></button>
        </form>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</main>
</body>
</html>
        <?php
    }
}
