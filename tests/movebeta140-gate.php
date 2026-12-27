<?php
// This fixture exists outside the restored store and never changes its code.
if (PHP_SAPI !== 'cli-server') exit;
if (file_exists('/gate/down')) {
    http_response_code(503);
    echo 'Simulated unavailable target';
    exit;
}
return false;
