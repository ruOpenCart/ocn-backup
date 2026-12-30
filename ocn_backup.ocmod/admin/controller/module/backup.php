<?php
declare(strict_types=1);

namespace Opencart\Admin\Controller\Extension\OcnBackup\Module;

use OcnBackup\Runtime;
use OcnBackup\Monitor;
require_once DIR_EXTENSION . 'ocn_backup/system/library/monitor.php';
use OcnBackup\CloudSetup;
use OcnBackup\CloudQueue;
use OcnBackup\Engine;
use OcnBackup\Schedule;
use Opencart\System\Library\Extension\OcnBackup\Kit\Package;

require_once DIR_EXTENSION . 'ocn_backup/system/library/schedule.php';
require_once DIR_EXTENSION . 'ocn_backup/system/library/cloud.php';
require_once DIR_EXTENSION . 'ocn_backup/system/library/cloud_setup.php';
require_once DIR_EXTENSION . 'ocn_backup/system/library/cloud_queue.php';
require_once DIR_EXTENSION . 'ocn_backup/system/library/notice.php';

final class Backup extends \Opencart\System\Engine\Controller {
    private const ROUTE = 'extension/ocn_backup/module/backup';
    private const RIGHTS = ['create', 'download', 'restore', 'delete', 'schedule', 'history', 'cloud'];
    private const PERMISSION = 'extension/ocn_backup/permission/';

    public function install(): void {
        if (!$this->user->hasPermission('modify', 'extension/module')
            || ($this->request->get['route'] ?? '') !== 'extension/module.install') {
            return;
        }
        $this->load->model('extension/ocn_backup/kit/setup');
        $this->model_extension_ocn_backup_kit_setup->install();
        $this->historyEvents();
        $this->widgetEvent();
        $this->load->model('setting/cron');
        $this->model_setting_cron->deleteCronByCode('ocn_backup');
        $this->model_setting_cron->addCron('ocn_backup', 'OCN Backup', 'minute', 'extension/ocn_backup/cron/backup', false);
        $this->load->model('user/user_group');
        foreach (self::RIGHTS as $right) {
            $this->model_user_user_group->addPermission($this->user->getGroupId(), 'modify', self::PERMISSION . $right);
        }
    }

    public function uninstall(): void {
        if (!$this->user->hasPermission('modify', 'extension/module')
            || ($this->request->get['route'] ?? '') !== 'extension/module.uninstall') {
            return;
        }
        $this->load->model('extension/ocn_backup/kit/setup');
        $this->model_extension_ocn_backup_kit_setup->uninstall();
        $this->load->model('setting/event');
        $this->model_setting_event->deleteEventByCode(self::AUTO_EVENT);
        $this->model_setting_event->deleteEventByCode(self::WIDGET);
        $this->load->model('setting/cron');
        $this->model_setting_cron->deleteCronByCode('ocn_backup');
        $this->load->model('user/user_group');
        foreach ($this->model_user_user_group->getUserGroups() as $group) {
            foreach (self::RIGHTS as $right) {
                $this->model_user_user_group->removePermission((int)$group['user_group_id'], 'modify', self::PERMISSION . $right);
            }
        }
    }

    private const WIDGET = 'ocn_backup_widget';

    private function widgetEvent(): void {
        $this->load->model('setting/event');
        if (!$this->model_setting_event->getEventByCode(self::WIDGET)) {
            $this->model_setting_event->addEvent([
                'code'=>self::WIDGET, 'description'=>'OCN Backup',
                'trigger'=>'admin/view/common/dashboard/before', 'action'=>self::ROUTE.'.widget',
                'status'=>1, 'sort_order'=>10
            ]);
        }
    }

    public function widget(string &$route, array &$data): void {
        if ($route !== 'common/dashboard' || !$this->user->isLogged()
            || !$this->user->hasPermission('access', self::ROUTE) || !isset($data['rows'])) return;
        try {
            // The dashboard view shares the language registry with this event.
            $this->load->language(self::ROUTE, 'ocn_backup_widget');
            $t = json_decode($this->language->get('ocn_backup_widget_backup_ui'), true, 512, JSON_THROW_ON_ERROR);
            $state = 'unavailable';
            $stamp = '';
            try {
                $engine = Runtime::open(dirname(DIR_APPLICATION), DB_HOSTNAME, (int)DB_PORT, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PREFIX);
                $copies = $engine->status()['copies'];
                $s = (new Schedule($engine))->status();
                $this->load->model('setting/cron');
                $cron = $this->model_setting_cron->getCronByCode('ocn_backup');
                $state = !$copies ? 'empty' : (empty($cron['status']) ? 'off' : ($s['cron_state'] ?? 'waiting'));
                if ($copies) $stamp = gmdate('Y-m-d H:i', strtotime($copies[0]['completed'])) . ' UTC';
            } catch (\Throwable) {}
            $link = $this->url->link(self::ROUTE, 'user_token=' . $this->session->data['user_token']);
            $html = $this->load->view('extension/ocn_backup/module/widget', [
                'stamp'=>$stamp, 'label'=>$t['cron_'.$state], 'link'=>$link, 'title'=>$t['tab_overview']
            ]);
            array_unshift($data['rows'], [['width'=>12, 'output'=>$html]]);
        } catch (\Throwable) {
            error_log('OCN Backup widget unavailable');
        }
    }

    private const AUTO_EVENT = 'ocn_backup_history_auto';
    private array $updating = [];

    private function historyEvents(): void {
        if (getenv('OCN_HISTORY_AUTO') !== '1') return;
        try {
            $this->load->model('setting/event');
            if ($this->model_setting_event->getEventByCode(self::AUTO_EVENT)) return;
            $hooks = [
                'controller/marketplace/installer.install/before'=>'historyBefore',
                'controller/marketplace/installer.install/after'=>'historyAfter',
                'controller/marketplace/installer.xml/after'=>'historyAfter',
                'controller/marketplace/installer.uninstall/before'=>'historyBefore',
                'controller/marketplace/installer.uninstall/after'=>'historyAfter',
                'model/extension/*/kit/update.apply/before'=>'historyBefore',
                'model/extension/*/kit/update.apply/after'=>'historyAfter',
                'model/extension/*/kit/version.endpoint/after'=>'historyAfter'
            ];
            foreach ($hooks as $trigger=>$method) {
                $this->model_setting_event->addEvent([
                    'code'=>self::AUTO_EVENT, 'description'=>'OCN Backup · code history',
                    'trigger'=>'admin/'.$trigger, 'action'=>self::ROUTE.'.'.$method,
                    'status'=>1, 'sort_order'=>10
                ]);
            }
        } catch (\Throwable) {
            try { $this->model_setting_event->deleteEventByCode(self::AUTO_EVENT); } catch (\Throwable) {}
            error_log('OCN Backup: failed to register code history events');
        }
    }

    public function historyBefore(string $route = ''): void {
        $this->historyEvent($route, true);
    }

    public function historyAfter(string $route = ''): void {
        $this->historyEvent($route, false);
    }

    private function historyEvent(string $route, bool $before): void {
        if (getenv('OCN_HISTORY_AUTO') !== '1' || !$this->user->isLogged()
            || !$this->user->hasPermission('modify', 'marketplace/installer')) return;
        try {
            if (preg_match('~^extension/([a-zA-Z0-9_-]{1,128})/kit/(update\.apply|version\.endpoint)$~D', $route, $match)) {
                $code = $match[1];
                // Backup's own Kit call holds the vault lock. Handle it outside whileIdle().
                if ($code === 'ocn_backup') return;
                if ($match[2] === 'version.endpoint') {
                    if (isset($this->updating[$code])) {
                        unset($this->updating[$code]);
                        $this->captureEvent('update', 'failed', $code);
                    }
                    return;
                }
                if ($before) $this->updating[$code] = true;
                else unset($this->updating[$code]);
                $this->captureEvent('update', $before ? 'before' : 'after', $code);
                return;
            }
            if (!in_array($route, ['marketplace/installer.install','marketplace/installer.xml','marketplace/installer.uninstall'], true)
                || $route !== ($this->request->get['route'] ?? '')) return;
            $operation = $route === 'marketplace/installer.uninstall' ? 'uninstall' : 'install';
            if ($before && $operation === 'install' && (int)($this->request->get['page'] ?? 1) !== 1) return;
            $response = $before ? [] : json_decode($this->response->getOutput(), true);
            if (!$before && !isset($response['error']) && !isset($response['success'])) return; // More installer pages.
            $id = (int)($this->request->get['extension_install_id'] ?? 0);
            if (!$id) return;
            $this->load->model('setting/extension');
            $code = $this->model_setting_extension->getInstall($id)['code'] ?? '';
            if ($code && $code !== 'ocn_backup') {
                $this->captureEvent($operation, $before ? 'before' : (isset($response['success']) ? 'after' : 'failed'), $code);
            }
        } catch (\Throwable) {
            error_log('OCN Backup: failed to read installer history event');
        }
    }

    private function captureEvent(string $operation, string $stage, string $code): void {
        if (getenv('OCN_HISTORY_AUTO') !== '1') return;
        try {
            require_once DIR_EXTENSION . 'ocn_backup/system/library/history_auto.php';
            \OcnBackup\HistoryAuto::record($operation, $stage, $code);
        } catch (\Throwable) {
            error_log('OCN Backup: automatic history unavailable');
        }
    }

    private function allowed(string $right): bool {
        if ($right === 'cloud' && !$this->user->hasPermission('modify', self::ROUTE)) return false;
        if ($right === 'schedule' && (!$this->allowed('create') || !$this->allowed('delete'))) {
            return false;
        }
        return $this->user->hasPermission('modify', self::PERMISSION . $right);
    }

    private function fileEnabled(): bool {
        return PHP_OS_FAMILY==='Linux' && $this->allowed('create') && $this->allowed('download')
            && $this->allowed('restore') && $this->allowed('delete') && $this->user->hasPermission('modify',self::ROUTE)
            && $this->config->get('config_maintenance') && class_exists(\OcnBackup\Writers::class,false)
            && \OcnBackup\Writers::active((string)getenv('OCN_BACKUP_DIR'));
    }

    private function fileAction(\OcnBackup\Engine $engine, array $post, string $action): array {
        $operator=$this->user->getId();
        $slot=$action==='file_undo'?'ocn_backup_file_reverse':'ocn_backup_file';
        if ($action==='file_resume' && empty($this->session->data[$slot])) $slot='ocn_backup_file_reverse';
        $plan=$this->session->data[$slot]??[];
        if ($action==='file_plan') {
            $plan=['operator'=>$operator,'id'=>$post['id']??'','digest'=>$post['digest']??'','key'=>$post['key']??''];
            $plan+=$engine->fileRestore($plan,$action,$this->mayInstall());
        } else {
            if (!$plan || $plan['operator']!==$operator || $plan['until']<=time()) throw new \RuntimeException('expired');
            if ($action!=='file_resume') {
                $states=match ($action) {
                    'file_prepare'=>['changed','missing'], 'file_check'=>['pending'],
                    'file_apply'=>['ready'], 'file_undo'=>['applied']
                };
                if (!in_array($plan['state'],$states,true) || !hash_equals($plan['token'],$post['token']??'')
                    || ($action!=='file_check' && (($post['tested']??'')!=='1'||($post['ocn_risk_ack']??'')!=='1'))) {
                    throw new \RuntimeException('confirmation');
                }
            }
            if ($action==='file_prepare') {
                $plan['scope']=hash('sha256',serialize($plan));
                $job=$engine->enqueueSafety($plan['scope']);
                $plan['checkpoint']=['id'=>$job['id']];
                $plan['state']='pending';
                unset($this->session->data['ocn_backup_reverse'],$this->session->data['ocn_backup_file_reverse']);
            } elseif ($action==='file_check') {
                $job=$engine->safetyStatus($plan['checkpoint']['id'],$plan['scope']);
                if ($job['state']==='failed') throw new \RuntimeException('copy');
                if ($job['state']==='done') {
                    $plan['checkpoint']['digest']=$job['sha256'];
                    $plan=array_replace($plan,$engine->fileRestore($plan,$action,$this->mayInstall()));
                }
            } elseif ($action!=='file_resume') {
                $plan=array_replace($plan,$engine->fileRestore($plan,$action,$this->mayInstall()));
            }
        }
        if ($action!=='file_resume' && !($action==='file_check' && $plan['state']==='pending')) {
            $plan['token']=bin2hex(random_bytes(32));
            if ($plan['state']!=='applied') $plan['until']=time()+($plan['state']==='pending'?86400:300);
            if ($plan['state']==='applied') {
                unset($this->session->data[$slot]);
                $slot='ocn_backup_file_reverse';
            }
            if (in_array($plan['state'],['same','undone'],true)) unset($this->session->data[$slot]);
            else $this->session->data[$slot]=$plan;
        }
        $result=array_intersect_key($plan,array_flip(['state','id','path','token','until','backup']));
        $result['before']=$plan['before']===null?null:array_intersect_key($plan['before'],['bytes'=>1,'sha256'=>1]);
        $result['point']=$plan['checkpoint']['id']??null;
        return $result;
    }

    private function entityEnabled(): bool {
        return $this->trial() && $this->allowed('create') && $this->allowed('restore') && $this->allowed('download')
            && $this->user->hasPermission('modify', self::ROUTE)
            && class_exists(\OcnBackup\Writers::class, false) && \OcnBackup\Writers::active((string)getenv('OCN_BACKUP_DIR'))
            && $this->config->get('config_maintenance') && getenv('OCN_RESTORE_DIR')
            && getenv('OCN_ENTITY_OFFLINE_TARGET') === DB_DATABASE
            && getenv('OCN_ENTITY_USER') && getenv('OCN_ENTITY_USER') !== DB_USERNAME
            && getenv('OCN_ENTITY_USER') !== getenv('OCN_RESTORE_USER') && getenv('OCN_ENTITY_PASSWORD');
    }

    private function entityAction(array $post, string $action): array {
        $undo = $action === 'entity_undo';
        $apply = in_array($action, ['entity_apply','entity_prepare','entity_undo'], true);
        require_once DIR_EXTENSION . 'ocn_backup/system/library/entity.php';
        $id = filter_var($post['record'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>2147483647]]);
        $type = $post['kind'] ?? '';
        $key = $undo ? 'ocn_backup_reverse' : 'ocn_backup_entity';
        if (!$id || !is_string($type)) throw new \InvalidArgumentException();
        $route = match ($type) {
            'customer'=>'customer/customer',
            'manufacturer'=>'catalog/manufacturer',
            'information'=>'catalog/information',
            'setting'=>$id===1?'setting/setting':'setting/store',
            default=>null
        };
        if ($route && (!$this->user->hasPermission('access',$route) || !$this->user->hasPermission('modify',$route))) {
            throw new \RuntimeException('permission');
        }
        $operator = $this->user->getId();
        if ($action === 'entity_result') {
            $reverse = ($post['reverse'] ?? '') === '1';
            if ($reverse && !$this->allowed('delete')) throw new \RuntimeException('permission');
            $result = \OcnBackup\Entity::outcome($type,$id,$operator,$post['point'] ?? '',$reverse);
            if (in_array($result['state'], ['applied','undone'], true)) {
                $this->cache->delete('product');
                $this->cache->delete('category');
                if ($route) $this->cache->delete($type);
            }
            return $result;
        }
        $plan = $this->session->data[$key] ?? [];
        unset($this->session->data[$key]);
        if ($apply && (!$plan || $plan['until'] <= time() || $plan['id'] !== $id || $plan['type'] !== $type
            || $plan['operator'] !== $this->user->getId() || !hash_equals($plan['token'], $post['token'] ?? '')
            || ($post['tested'] ?? '') !== '1' || ($post['ocn_risk_ack'] ?? '') !== '1')) {
            throw new \RuntimeException('confirmation');
        }
        if ($apply) unset($this->session->data['ocn_backup_file_reverse'],$this->session->data['ocn_backup_file'],$this->session->data['ocn_backup_entity'], $this->session->data['ocn_backup_reverse']);
        if ($action === 'entity_prepare') {
            if (!empty($plan['checkpoint'])) throw new \RuntimeException('phase');
            $job = \OcnBackup\Entity::prepare($type,$id,$operator,$plan['digest']);
            $this->session->data['ocn_backup_pending'] = compact('type','id','operator') +
                ['fields'=>$plan['fields'] ?? '', 'point'=>$job['id'],'digest'=>$plan['digest'],'until'=>time()+86400];
            return $job;
        }
        if ($action === 'entity_check') {
            $pending = $this->session->data['ocn_backup_pending'] ?? [];
            if (!$pending || $pending['until'] < time() || $pending['id'] !== $id || $pending['type'] !== $type
                || $pending['operator'] !== $operator) throw new \RuntimeException('pending');
            $fields = $pending['fields'] ?? '';
            if ($type==='setting' && ($post['setting_key']??null)!==$fields) throw new \RuntimeException('setting');
            $result = \OcnBackup\Entity::review($type,$id,$operator,$pending['digest'],$pending['point'],$fields);
            if (!in_array($result['state'], ['ready','blocked'], true)) return $result;
        } else {
            $fields = $apply ? ($plan['fields'] ?? '') : ($post['fields'] ?? '');
            if ($type==='setting' && ($post['setting_key']??null)!==$fields) throw new \RuntimeException('setting');
            if (!is_string($fields) || (isset($post['fields']) && ($apply || $fields===''))) {
                throw new \InvalidArgumentException();
            }
            $result = \OcnBackup\Entity::admin($type, $id, $apply ? $plan['digest'] : null,
                $apply ? 'TESTED_BACKED_UP_OFFLINE' : '', $undo ? $plan['receipt'] : null,
                $apply ? ($plan['checkpoint'] ?? null) : null, $operator, $this->allowed('delete'), $fields);
        }
        if ($result['state'] === 'ready') {
            $result['token'] = bin2hex(random_bytes(32));
            $this->session->data[$key] = ['digest'=>$result['digest'], 'token'=>$result['token'],
                'fields'=>$fields, 'checkpoint'=>$result['checkpoint'] ?? null,
                'until'=>time()+300, 'id'=>$id, 'type'=>$type, 'operator'=>$this->user->getId()];
        }
        unset($result['digest']);
        if (isset($result['undo_until'])) {
            $result['undo'] = bin2hex(random_bytes(32));
            $this->session->data['ocn_backup_reverse'] = ['digest'=>$plan['digest'], 'token'=>$result['undo'], 'fields'=>$fields,
                'until'=>$result['undo_until'], 'id'=>$id, 'type'=>$type, 'operator'=>$this->user->getId(),
                'receipt'=>$result['receipt'] + ['checkpoint'=>$result['checkpoint']]];
        }
        unset($result['receipt']);
        if ($apply) unset($this->session->data['ocn_backup_pending']);
        if (in_array($result['state'], ['applied','undone'], true)) {
            $this->log->write('OCN Backup entity ' . $result['state'] . ' ' . $type);
            $this->cache->delete('product');
            $this->cache->delete('category');
            if ($route) $this->cache->delete($type);
        }
        return $result;
    }

    private function trial(): bool {
        $target = (string)getenv('OCN_RESTORE_DATABASE');
        return $target !== '' && strcasecmp($target, DB_DATABASE) !== 0 && getenv('OCN_RESTORE_USER')
            && getenv('OCN_RESTORE_USER') !== DB_USERNAME && getenv('OCN_RESTORE_PASSWORD');
    }

    // Return only allowlisted status codes and numeric values, never raw grants, paths or DB errors.
    private function diagnostics(): array {
        $vault = (string)getenv('OCN_BACKUP_DIR');
        $web = dirname(DIR_APPLICATION);
        $checks = [
            'platform' => PHP_OS_FAMILY === 'Linux' && PHP_INT_SIZE >= 8 && PHP_VERSION_ID >= 80100,
            'mysqli' => extension_loaded('mysqli'),
            'vault' => false, 'space' => false, 'guard' => false,
            'locks' => false, 'trial' => $this->trial(),
            'registered' => false, 'enabled' => false, 'recent' => false,
        ];
        foreach (self::RIGHTS as $right) $checks[$right] = $this->allowed($right);
        $free = 0;
        try {
            $checks['vault'] = $vault !== '' && realpath($vault) === $vault && is_dir($vault)
                && !(fileperms($vault) & 0077) && is_readable($vault) && is_writable($vault)
                && is_executable($vault) && !str_starts_with("$vault/", "$web/")
                && !is_link("$vault/.lock");
            if ($checks['vault']) {
                $free = (int)disk_free_space($vault);
                $checks['space'] = $free > 16777216;
                $checks['guard'] = class_exists(\OcnBackup\Writers::class,false) && \OcnBackup\Writers::active($vault);
            }
        } catch (\Throwable) {
            // A restricted filesystem must not hide the remaining diagnostics.
        }
        try {
            foreach ($this->db->query('SHOW GRANTS FOR CURRENT_USER')->rows as $row) {
                if (preg_match('/^GRANT (.+?) ON (.+?) TO /i', (string)reset($row), $grant)
                    && in_array($grant[2], ['*.*', '`'.str_replace('`','``',DB_DATABASE).'`.*'], true)
                    && preg_match('/(?:^|, )(ALL PRIVILEGES|LOCK TABLES)(?:, |$)/i', $grant[1])) {
                    $checks['locks'] = true;
                }
            }
        } catch (\Throwable) {
            // Roles and inherited grants must be checked by the database operator.
        }
        try {
            $row = $this->db->query("SELECT cycle, action, status, date_modified > date_added AS updated,
                TIMESTAMPDIFF(SECOND,date_modified,NOW()) AS age FROM `".DB_PREFIX."cron` WHERE code='ocn_backup' LIMIT 1")->row;
            $checks['registered'] = $row && $row['cycle']==='minute' && $row['action']==='extension/ocn_backup/cron/backup';
            $checks['enabled'] = $checks['registered'] && (bool)$row['status'];
            $checks['recent'] = $checks['enabled'] && $row['updated'] && $row['age'] >= 0 && $row['age'] <= 300;
        } catch (\Throwable) {
            // Keep the wizard accessible if the cron table is missing.
        }
        // Report web PHP limits only. Neither value establishes a safe store size.
        $memory = strtoupper(trim((string)ini_get('memory_limit')));
        $seconds = trim((string)ini_get('max_execution_time'));
        return [
            'checks'=>$checks, 'free'=>$free, 'php'=>PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.'.PHP_RELEASE_VERSION,
            'memory'=>preg_match('/^(?:-1|[0-9]{1,19}[KMG]?)$/D', $memory) ? $memory : null,
            'seconds'=>preg_match('/^[0-9]{1,10}$/D', $seconds) ? (int)$seconds : null
        ];
    }

    public function index(): void {
        // Finish setup after an in-place update from an older version.
        if ($this->mayInstall()) {
            $this->historyEvents();
            $this->widgetEvent();
        }
        $this->load->language(self::ROUTE);
        $title = $this->language->get('heading_title');
        $this->document->setTitle($title);
        $token = 'user_token=' . $this->session->data['user_token'];
        $this->load->model('extension/ocn_backup/kit/version');
        $panel = $this->model_extension_ocn_backup_kit_version->panel(self::ROUTE);
        $data = [
            // Backup supplies its own client for the CSRF and task checks.
            'backup_alerts' => $this->unreadAlerts(),
            'notification_link' => $this->url->link('tool/notification', $token),
            'version_panel' => explode('<script ', $panel, 2)[0],
            'version_source' => (bool)Package::current()->release(),
            'version_modify' => $this->mayInstall(),
            'heading_title' => $title, 'version' => Package::current()->version(),
            'risk_notice' => \OcnBackup\Notice::text((string)$this->config->get('config_language_admin')),
            'backup_ui' => json_decode($this->language->get('backup_ui'), true, 512, JSON_THROW_ON_ERROR),
            'csrf' => $this->session->data['ocn_backup_csrf'] ??= bin2hex(random_bytes(32)),
            'api' => $this->url->link(self::ROUTE . '.api', $token, true),
            'file_enabled' => $this->fileEnabled(),
            'entity_enabled' => $this->entityEnabled(),
            'restore_enabled' => $this->trial(),
            'files_restore_enabled' => $this->trial() && getenv('OCN_RESTORE_DIR'),
            'breadcrumbs' => [
                ['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
                ['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=module')],
                ['text' => $title, 'href' => $this->url->link(self::ROUTE, $token)]
            ]
        ];
        foreach (self::RIGHTS as $right) {
            $data['can_' . $right] = $this->allowed($right);
        }
        foreach (['header','column_left','footer'] as $part) {
            $data[$part] = $this->load->controller('common/' . $part);
        }
        $this->response->addHeader('Cache-Control: no-store');
        $this->response->setOutput($this->load->view(self::ROUTE, $data));
    }

    private function unreadAlerts(): array {
        if (!$this->user->hasPermission('access', 'tool/notification')) return [];
        try {
            $rows = $this->db->query("SELECT notification_id,title,text,date_added FROM `" . DB_PREFIX . "notification`
                WHERE status=0 AND (title='OCN Backup' OR title LIKE 'OCN Backup · %')
                ORDER BY notification_id DESC LIMIT 5")->rows;
            foreach ($rows as &$row) {
                $row['href'] = $this->url->link('tool/notification.info',
                    'user_token=' . $this->session->data['user_token'] . '&notification_id=' . (int)$row['notification_id']);
            }
            return $rows;
        } catch (\Throwable) {
            return [];
        }
    }

    private function mayInstall(): bool {
        return $this->user->hasPermission('modify', self::ROUTE)
            && $this->user->hasPermission('modify', 'marketplace/installer');
    }

    public function release(): void {
        $this->load->language(self::ROUTE);
        $this->response->addHeader('Content-Type: application/json');
        $this->response->addHeader('Cache-Control: no-store');
        $post = $this->request->post;
        $action = $post['action'] ?? null;
        if (!$this->user->isLogged() || !$this->user->hasPermission('access', self::ROUTE)
            || $this->request->server['REQUEST_METHOD'] !== 'POST'
            || empty($this->session->data['ocn_backup_csrf']) || !is_string($post['csrf'] ?? null)
            || !hash_equals($this->session->data['ocn_backup_csrf'], $post['csrf'])) {
            $this->reject('error_csrf');
            return;
        }
        if ($action !== 'check' && ($action !== 'apply' || !$this->mayInstall()
            || ($post['tested'] ?? '') !== '1' || ($post['ocn_risk_ack'] ?? '') !== '1')) {
            $this->reject('error_permission');
            return;
        }
        $this->load->model('extension/ocn_backup/kit/version');
        require_once DIR_EXTENSION . 'ocn_backup/admin/model/module/package_update.php';
        // Use the OpenCart model registry for this request only.
        $this->registry->set('fallback_model_extension_ocn_backup_kit_update',
            new \Opencart\Admin\Model\Extension\OcnBackup\Module\PackageUpdate($this->registry));
        $endpoint = fn() => $this->model_extension_ocn_backup_kit_version->endpoint(self::ROUTE);
        if ($action === 'check' || !Package::current()->release()) {
            $endpoint();
            return;
        }
        try {
            $engine = Runtime::open(dirname(DIR_APPLICATION), DB_HOSTNAME, (int)DB_PORT,
                DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PREFIX);
            $this->captureEvent('update', 'before', 'ocn_backup');
            try {
                $engine->whileIdle($endpoint);
            } finally {
                $outcome = json_decode($this->response->getOutput(), true);
                $this->captureEvent('update', isset($outcome['version']) && !isset($outcome['error']) ? 'after' : 'failed', 'ocn_backup');
            }
        } catch (\Throwable $error) {
            $this->reject($error->getMessage() === 'busy' ? 'error_update_busy' : 'error_failed', '409 Conflict');
        }
    }

    private function reject(string $key, string $status = '403 Forbidden'): void {
        $this->response->addHeader('HTTP/1.1 ' . $status);
        $this->response->setOutput(json_encode(['error' => $this->language->get($key)]));
    }

    private function related(array $selection): array {
        if (!$selection || !is_file(DIR_SYSTEM . 'helper/db_schema.php')) {
            return [];
        }
        require_once DIR_SYSTEM . 'helper/db_schema.php';
        $selected = array_fill_keys($selection, true);
        $missing = [];
        foreach (oc_db_schema() as $table) {
            $name = DB_PREFIX . $table['name'];
            foreach ($table['foreign'] ?? [] as $key) {
                $parent = DB_PREFIX . $key['table'];
                if (isset($selected[$name]) !== isset($selected[$parent])) {
                    $missing[isset($selected[$name]) ? $parent : $name] = true;
                }
            }
        }
        return array_keys($missing);
    }

    private function cloudEnabled(): bool {
        return $this->allowed('cloud') && CloudSetup::available($this->request->server, HTTP_SERVER);
    }

    private function cloudStatus(Engine $engine): array {
        $cloud = \OcnBackup\Cloud::status();
        $cloud['setup'] = false;
        try {
            if ($this->cloudEnabled()) {
                $cloud['setup'] = true;
                foreach (\OcnBackup\Cloud::PROVIDERS as $provider) {
                    try {
                        $cloud['providers'][$provider] += (new CloudSetup($provider))->status();
                    } catch (\Throwable) {
                        $cloud['providers'][$provider]['unavailable'] = true;
                    }
                }
            }
        } catch (\Throwable) {
            // A missing private mount must never prevent local backups.
        }
        if ($this->allowed('cloud') && $cloud['mode'] === 'live') {
            try {
                $cloud['queue'] = (new CloudQueue($engine))->status();
            } catch (\Throwable) {
                // Keep the local vault accessible when queue metadata cannot be read.
                $cloud['queue_error'] = true;
            }
        }
        return $cloud;
    }

    private function mayUseCloud(string $action, array $post): bool {
        if (!in_array($post['provider'] ?? '', \OcnBackup\Cloud::PROVIDERS, true)) return false;
        $confirmed = ($post['tested'] ?? '') === '1';
        if ($action === 'cloud_authorize' || $action === 'cloud_exchange') {
            return $this->cloudEnabled() && (empty($post['reconnect']) || $confirmed);
        }
        if (getenv('OCN_CLOUD_MODE') !== 'live') return false;
        if ($action === 'cloud_list') return true;
        if (!$confirmed) return false;
        return match ($action) {
            'cloud_upload', 'cloud_resume' => $this->allowed('download'),
            'cloud_download' => $this->allowed('restore'),
            'cloud_configure' => $this->allowed('schedule') && $this->allowed('download'),
            default => false
        };
    }

    private function cloudAction(string $action, array $post): array {
        $provider = $post['provider'];
        if ($action === 'cloud_authorize' || $action === 'cloud_exchange') {
            $setup = new CloudSetup($provider);
            $this->session->data['ocn_backup_pending'] ??= [];
            $pending = &$this->session->data['ocn_backup_pending'];
            if ($action === 'cloud_authorize') return $setup->authorize($post, $pending);
            $exchange = static function () use ($setup, $post, &$pending): array {
                return $setup->exchange($post['code'] ?? '', $pending);
            };
            if (getenv('OCN_CLOUD_MODE') !== 'live') return $exchange();
        }
        $engine = Runtime::open(dirname(DIR_APPLICATION), DB_HOSTNAME, (int)DB_PORT,
            DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PREFIX);
        $queue = new CloudQueue($engine);
        if ($action === 'cloud_exchange') return $queue->reset($provider, $exchange);
        if ($action === 'cloud_configure') {
            $keep = $post['keep'] ?? '';
            if (!is_string($keep) || !preg_match('/^(?:0|[1-9][0-9]?|100)$/D', $keep)
                || !in_array($post['enabled'] ?? '', ['0', '1'], true)) {
                throw new \InvalidArgumentException('settings');
            }
            $queue->configure($provider, $post['enabled'] === '1', (int)$keep, true);
        } else {
            $queue->enqueue($provider, substr($action, 6), $post['id'] ?? '', $post['digest'] ?? '');
        }
        return ['ok' => true];
    }

    public function api(): void {
        $this->load->language(self::ROUTE);
        $this->response->addHeader('Cache-Control: no-store');
        $this->response->addHeader('Content-Type: application/json');
        $post = $this->request->post;
        if (!$this->user->isLogged() || !$this->user->hasPermission('access', self::ROUTE)
            || $this->request->server['REQUEST_METHOD'] !== 'POST'
            || empty($this->session->data['ocn_backup_csrf']) || !is_string($post['csrf'] ?? null)
            || !hash_equals($this->session->data['ocn_backup_csrf'], $post['csrf'])) {
            $this->reject('error_csrf');
            return;
        }
        $action = $post['action'] ?? '';
        $right = match ($action) {
            'start', 'step' => 'create',
            'cloud_authorize', 'cloud_exchange', 'cloud_list', 'cloud_upload', 'cloud_resume',
            'cloud_download', 'cloud_configure' => 'cloud',
            'budget', 'schedule', 'acknowledge' => 'schedule',
            'file_plan','file_prepare','file_check','file_apply','file_undo','file_resume' => $this->fileEnabled()?'restore':null,
            'restore_history' => 'restore',
            'entity_undo' => $this->entityEnabled() && getenv('OCN_ENTITY_UNDO') === '1' ? 'delete' : null,
            'entity_batch', 'entity_plan', 'entity_prepare', 'entity_check', 'entity_result', 'entity_apply' => $this->entityEnabled() ? 'restore' : null,
            'rules' => $this->allowed('restore') ? 'schedule' : null,
            'destinations' => $this->allowed('cloud') && $this->allowed('download') ? 'schedule' : null,
            'protect', 'undo', 'purge' => 'delete',
            'history', 'capture', 'changes', 'diff' => 'history',
            'compare', 'chain', 'browse', 'single_file' => 'download',
            'storage_test' => 'create',
            'transfer_items' => $this->allowed('restore') ? 'download' : null,
            'download', 'restore', 'delete' => $action,
            'status', 'preview', 'diagnostics' => '',
            default => null
        };
        if ($right === null || ($right && !$this->allowed($right)) || ($action === 'restore' && !$this->trial())
            || ($action === 'schedule' && array_key_exists('probe_days', $post) && !$this->allowed('restore'))
            || ((in_array($action, ['delete','protect','undo','purge'], true) || ($action === 'schedule' && ($post['enabled'] ?? '') === '1'))
                && ($post['tested'] ?? '') !== '1')) {
            $this->reject('error_permission');
            return;
        }
        if ($action !== 'diagnostics' && !getenv('OCN_BACKUP_DIR')) {
            $this->reject('error_storage', '409 Conflict');
            return;
        }
        $mask = umask(0077);
        set_error_handler(static function (): never {
            throw new \RuntimeException('I/O');
        });
        try {
            if ($action === 'diagnostics') {
                $this->response->setOutput(json_encode($this->diagnostics(), JSON_THROW_ON_ERROR));
                return;
            }
            if ($right === 'cloud') {
                if (!$this->mayUseCloud($action, $post)) {
                    $this->reject('error_permission');
                    return;
                }
                $result = $this->cloudAction($action, $post);
                $this->response->setOutput(json_encode($result, JSON_THROW_ON_ERROR));
                return;
            }
            if ($action === 'entity_batch') {
                $kind = $post['kind'] ?? '';
                $phase = $post['phase'] ?? '';
                if (!in_array($kind,['category','product'],true) || !$this->allowed('create') || !$this->allowed('download')
                    || !$this->allowed('delete') || !$this->user->hasPermission('modify','catalog/'.$kind)
                    || !$this->user->hasPermission('access','catalog/'.$kind)) throw new \RuntimeException('permission');
                $key = 'ocn_backup_batch';
                $plan = $this->session->data[$key] ?? [];
                if ($phase === 'plan') unset($this->session->data[$key]);
                if ($phase==='apply') throw new \RuntimeException('phase');
                if (in_array($phase,['prepare','step'],true)) {
                    unset($this->session->data[$key]);
                    if (($post['tested'] ?? '') !== '1' || ($post['ocn_risk_ack'] ?? '') !== '1'
                        || ($plan['until'] ?? 0) <= time() || $phase !== $plan['next']
                        || !hash_equals($plan['token'],$post['token'] ?? '')
                        || $plan['point'] !== ($post['point'] ?? '') || $plan['digest'] !== ($post['digest'] ?? '')) {
                        throw new \RuntimeException('confirmation');
                    }
                }
                require_once DIR_EXTENSION.'ocn_backup/system/library/entity.php';
                if ($phase==='search') {
                    $rows=\OcnBackup\Entity::candidates($kind,trim($post['query']??''));
                    $this->response->setOutput(json_encode($rows,JSON_THROW_ON_ERROR));
                    return;
                }
                $result = \OcnBackup\Entity::batch($kind,$post['ids'] ?? '',$this->user->getId(),$phase,
                    $post['digest'] ?? '',$post['point'] ?? '');
                if (in_array($result['state'],['ready','reviewed','progress'],true) && isset($result['digest'])) {
                    $this->session->data[$key] = ['until'=>time()+300,'token'=>$result['token']=bin2hex(random_bytes(24)),
                        'point'=>$result['point'] ?? '', 'digest'=>$result['digest'],'next'=>$phase==='plan'?'prepare':'step'];
                }
                if (in_array($phase,['step','outcome','resume'],true)) {
                    $this->cache->delete('product');
                    $this->cache->delete('category');
                }
                $this->response->setOutput(json_encode($result,JSON_THROW_ON_ERROR));
                return;
            }
            if (in_array($action, ['entity_plan','entity_prepare','entity_check','entity_result','entity_apply','entity_undo'], true)) {
                $this->response->setOutput(json_encode($this->entityAction($post, $action), JSON_THROW_ON_ERROR));
                return;
            }
            $restore = $action === 'restore';
            $engine = Runtime::open(dirname(DIR_APPLICATION), DB_HOSTNAME, (int)DB_PORT,
                $restore ? getenv('OCN_RESTORE_USER') : DB_USERNAME,
                $restore ? getenv('OCN_RESTORE_PASSWORD') : DB_PASSWORD,
                $restore ? getenv('OCN_RESTORE_DATABASE') : DB_DATABASE, DB_PREFIX);
            if (str_starts_with($action,'file_')) {
                $this->response->setOutput(json_encode($this->fileAction($engine,$post,$action),JSON_THROW_ON_ERROR));
                return;
            }
            if ($action === 'restore_history') {
                $reverse = $this->session->data['ocn_backup_reverse'] ?? [];
                if (($reverse['operator'] ?? null) !== $this->user->getId() || !$this->allowed('delete')
                    || !$this->entityEnabled() || getenv('OCN_ENTITY_UNDO') !== '1') $reverse = [];
                $file=$this->session->data['ocn_backup_file_reverse']??[];
                if (($file['state']??'')==='applied' && $file['operator']===$this->user->getId() && $this->fileEnabled()) {
                    $reverse=['receipt'=>['checkpoint'=>$file['checkpoint']],'until'=>$file['until']];
                }
                $this->response->addHeader('Cache-Control: private, no-store');
                $this->response->setOutput(json_encode(\OcnBackup\RestoreHistory::report((string)getenv('OCN_BACKUP_DIR'),
                    $reverse['receipt']['checkpoint']['id'] ?? null,$reverse['until'] ?? null),JSON_THROW_ON_ERROR));
                return;
            }
            $id = $post['id'] ?? '';
            $profile = $post['profile'] ?? 'database';
            $selection = $post['selection'] ?? [];
            if ($action === 'single_file') {
                [$stream,$name] = $engine->inspectFiles($post,true,$this->allowed('restore'));
                header('Cache-Control: private, no-store');
                header('X-Content-Type-Options: nosniff');
                header('Content-Type: application/octet-stream');
                header("Content-Disposition: attachment; filename=\"backup-file.bin\"; filename*=UTF-8''".$name);
                try { fpassthru($stream); } finally { fclose($stream); }
                return;
            }
            if ($action === 'download') {
                $format = $post['format'] ?? 'data.sql';
                $file = fopen($engine->download($id, $format), 'rb');
                header('Cache-Control: no-store');
                header('Content-Type: application/octet-stream');
                header('Content-Disposition: attachment; filename="ocn-' . $id . '-' . $format . '"');
                fpassthru($file);
                fclose($file);
                return;
            }
            $schedule = new Schedule($engine);
            if ($right === 'history') {
                require_once DIR_EXTENSION . 'ocn_backup/system/library/history.php';
                $history = new \OcnBackup\History(dirname(DIR_APPLICATION), rtrim(DIR_APPLICATION, '/'), getenv('OCN_BACKUP_DIR'));
            }
            if ($action === 'schedule' && !$this->allowed('restore') && ($post['enabled'] ?? '') === '1') {
                $this->load->model('setting/cron');
                $cron = $this->model_setting_cron->getCronByCode('ocn_backup');
                $saved = $schedule->status();
                if (empty($cron['status']) && ($saved['probe_days'] || $saved['rules'] || $saved['report'])) {
                    $this->reject('error_permission');
                    return;
                }
            }
            if ($action==='destinations' && in_array($post['op']??'',['push','pull'],true) && !$this->allowed('restore')) {
                $this->reject('error_permission');
                return;
            }
            if ($action === 'destinations') require_once DIR_EXTENSION . 'ocn_backup/system/library/destinations.php';
            $result = match ($action) {
                'rules' => $schedule->rules($post),
                'destinations' => \OcnBackup\Destinations::api($engine, $post),
                'protect' => $engine->protect($id, $post['digest'] ?? '', (int)($post['days'] ?? 0)),
                'undo', 'purge' => $engine->recycleAction($id, $post['digest'] ?? '', $action === 'purge'),
                'history' => $history->status(),
                'capture' => $history->capture(($post['git'] ?? '') === '1'),
                'changes' => $history->changes($id, $post['base'] ?? ''),
                'diff' => $history->diff($id, $post['base'] ?? '', $post['path'] ?? ''),
                'budget' => $schedule->budget($post),
                'schedule' => $schedule->configure($post, null, $this->allowed('restore')),
                'acknowledge' => $schedule->acknowledge(),
                'preview' => $engine->preview($profile, $selection, $post),
                'start' => $engine->start($profile, $selection, $post),
                'transfer_items' => $engine->transferItems($id, $post['digest'] ?? '', $post['kind'] ?? '', trim($post['search'] ?? '')),
                'browse' => $engine->inspectFiles($post,false,$this->fileEnabled(),$this->mayInstall()),
                'storage_test' => $engine->storageTest(),
                'compare' => $engine->compare($post['base'] ?? '', $id, $post['base_digest'] ?? '', $post['digest'] ?? ''),
                'chain' => $engine->chain((string)($post['id'] ?? '')),
                'status' => $engine->overview() + ['health'=>$engine->health(),'fleet'=>$this->allowed('schedule') ? Monitor::fleet() : [], 'schedule' => $schedule->status(), 'cloud' => $this->cloudStatus($engine)],
                'step' => $engine->step($id, filter_var($post['cursor'] ?? null, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)),
                'delete' => $engine->delete($id, true),
                'restore' => $engine->restore($id, $post['digest'] ?? '', DB_DATABASE)
            };
            if (in_array($action, ['schedule', 'status', 'acknowledge'], true)) {
                $this->load->model('setting/cron');
                $cron = $this->model_setting_cron->getCronByCode('ocn_backup');
                if ($action === 'schedule') {
                    if (!$cron) {
                        throw new \RuntimeException('cron');
                    }
                    $this->model_setting_cron->editStatus((int)$cron['cron_id'], $result['enabled']);
                } elseif (empty($cron['status'])) {
                    if ($action === 'status') {
                        $result['schedule']['enabled'] = false;
                        $result['schedule']['next'] = null;
                        $result['schedule']['nearest'] = null;
                        $result['schedule']['cron_state'] = 'off';
                    } else {
                        $result['enabled'] = false;
                        $result['next'] = null;
                    }
                }
            }
            if ($action === 'schedule' || $action === 'acknowledge') {
                $result += $schedule->status();
            }
            if ($action === 'status' && $this->allowed('restore')) {
                $result['restore_progress'] = \OcnBackup\Files::restoreProgress(getenv('OCN_BACKUP_DIR'));
            }
            if ($action === 'status' && !$this->allowed('cloud')) unset($result['audit']);
            if ($action === 'status' && !$this->allowed('delete')) unset($result['trash']);
            if ($action === 'preview' && $profile === 'custom') {
                $result['related'] = $this->related($selection);
            }
            if (isset($result['job']['point_ticket'])) {
                unset($result['job']['point_ticket']);
                $result['job']['updater'] = true;
            }
            $this->response->setOutput(json_encode($result, JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            $this->reject(in_array($action, ['cloud_exchange', 'cloud_authorize'], true) ? 'error_cloud_setup' : 'error_failed', '409 Conflict');
        } finally {
            restore_error_handler();
            umask($mask);
        }
    }
}
