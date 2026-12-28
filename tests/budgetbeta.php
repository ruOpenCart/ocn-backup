<?php
declare(strict_types=1);

use OcnBackup\Schedule;

// Reuse the isolated vault after the baseline rotation tests.
require __DIR__.'/policy150.php';
require __DIR__.'/../ocn_backup.ocmod/system/library/schedule.php';
$s = new Schedule($engine);
$preview = ['mode'=>'preview','profile'=>'full','limit_mib'=>'1'];
$reject = static function (array $input) use ($s): void {
    try {
        $s->budget($input);
        throw new LogicException('unexpected acceptance');
    } catch (RuntimeException $e) {
        checkPolicy(in_array($e->getMessage(), ['busy','schedule'], true), $e->getMessage());
    }
};
foreach (['-1','2.5','1e3','00','1000000000',[]] as $bad) $reject(['limit_mib'=>$bad]+$preview);
$stale = $s->budget($preview);
$index = json_decode(file_get_contents("$vault/.automatic.json"),true);
file_put_contents("$web/image/example.jpg",str_repeat('b',620000));
$old = $make();
$new = $make();
file_put_contents("$vault/.automatic.json",json_encode($index));
$save = ['mode'=>'save','tested'=>'1','ocn_risk_ack'=>'1']+$preview;
$reject($save+['token'=>$stale['token']]);
$plan = $s->budget($preview);
checkPolicy(array_column($plan['candidates'],'id') === $plan['removed']
    && array_sum(array_column($plan['candidates'],'bytes')) === $plan['total']-$plan['bytes'],'candidate list');
checkPolicy($plan['met'] && in_array($old,$plan['removed'],true) && !in_array($new,$plan['removed'],true)
    && $plan['total'] > 1048576 && $plan['bytes'] < 1048576,'plan');
$save['token'] = $plan['token'];
$reject(['tested'=>'0']+$save);
$reject(['ocn_risk_ack'=>'0']+$save);
$reject(['profile'=>'database']+$save);
$reject(['limit_mib'=>'0']+$save);
checkPolicy(!file_exists("$vault/.schedule.json"),'preview wrote policy');
checkPolicy($s->budget($save)['saved'] && is_dir("$vault/$old"),'save deleted data');
$reject($save);
$limits = $s->budget(['mode'=>'read'])['limits'];
checkPolicy($limits === ['full'=>1048576],'profile');
putenv('OCN_BACKUP_LIMIT_BYTES=1');
$server = $s->budget($preview);
checkPolicy(!$server['met'] && $server['limit'] === 1,'server override');
$reject(['token'=>$server['token']]+$save);
putenv('OCN_BACKUP_LIMIT_BYTES');
$result = $engine->rotate($engine->automatic('full'),7,4,$limits['full']);
checkPolicy($result['removed'] === $plan['removed'] && $result['storage']['bytes'] === $plan['bytes'],'parity');
echo "PASS admin budget validation, stale plan, replay, override, deferred deletion, parity\n";
