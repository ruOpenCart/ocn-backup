<?php
declare(strict_types=1);

namespace OcnBackup;

final class Notice {
    public static function text(string $language): string {
        return str_starts_with(strtolower($language), 'ru')
            ? 'Восстановление и откат могут привести к потере данных и остановке магазина. Сначала проверьте всю процедуру на тестовом магазине и сохраните независимую копию. Работайте с действующим магазином, только если понимаете последствия. Вы используете это ПО на свой страх и риск. Автор не несёт никакой ответственности.'
            : 'Restoring or rolling back can cause data loss and downtime. Test the entire procedure on a test store first and keep an independent backup. Proceed on a live store only if you understand the consequences. You use this software at your own risk. The author accepts no liability whatsoever.';
    }
}
