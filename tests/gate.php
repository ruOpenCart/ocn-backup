<?php
// Observe admission without joining the writer pool.
if (getenv('OCN_LARGE_TEST') !== 'isolated') exit(2);
$gate = fopen('/srv/large-vault/.admission','r');
$end = time()+900;
while (time() < $end) {
    if (!flock($gate, LOCK_SH | LOCK_NB)) {
        $start = hrtime(true);
        if (!flock($gate, LOCK_SH)) exit(1);
        file_put_contents('/handoff/paused',sprintf("admission paused %.3fs\n",(hrtime(true)-$start)/1e9));
        exit;
    }
    flock($gate, LOCK_UN);
    usleep(10000);
}
exit(1);
