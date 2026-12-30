<?php
declare(strict_types=1);

function seedRanges(mysqli $source): void {
    $source->set_charset('utf8mb4');
    $source->query("CREATE TABLE oc_a_ranges (grp INT, id BIGINT UNSIGNED, v VARCHAR(50), b VARBINARY(8),
        PRIMARY KEY(grp,id)) ENGINE=InnoDB CHARSET=utf8mb4");
    $source->query('CREATE TEMPORARY TABLE digits (n INT PRIMARY KEY)');
    $source->query('INSERT INTO digits VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
    // Reopening a temporary table in a self join is not portable across MySQL versions.
    for ($i=1; $i<=4; $i++) $source->query("CREATE TEMPORARY TABLE d$i AS SELECT * FROM digits");
    $source->query("INSERT INTO oc_a_ranges SELECT FLOOR(k/1000), 9000000000000000000+3*(k%1000),
        IF(k%17=0,NULL,CONCAT('Тест 🛒 ',k)), UNHEX(LPAD(HEX(k),8,'0'))
        FROM (SELECT a.n+10*b.n+100*c.n+1000*d.n+10000*e.n k FROM digits a,d1 b,d2 c,d3 d,d4 e) numberset");
    $source->query("INSERT INTO oc_a_ranges VALUES (100,1,NULL,0xFF),(100,2,'tail',NULL),(100,18446744073709551615,'end',0x00)");
    $source->query('CREATE TABLE oc_zz_heap (v INT) ENGINE=InnoDB');
    $source->query('INSERT INTO oc_zz_heap SELECT grp FROM oc_a_ranges ORDER BY grp,id LIMIT 8192');
}

function rangeFaults(mysqli $source, array $worker, string $id): void {
    $path=getenv('OCN_BACKUP_DIR')."/.$id/data.sql";
    foreach (['range','torn','repeat'] as $stop) {
        $result=runCli([...$worker,$id],0,$stop);
        $range=$result['sql_progress'];
        clearstatcache(true,$path);
        check($result['state']==='running' && $result['cursor']===0 && $result['bytes']===$range['confirmed_bytes']
            && !runCli(['status','opencart','oc_'])['copies'], 'unpublished range');
        echo "$stop table_rows=$range[table_rows] bytes=$range[confirmed_bytes] reused=$range[reused_bytes] disk=".filesize($path)."\n";
        if ($stop==='range') {
            check($range['table_rows']===32768,'boundary');
            $prefix=$range['confirmed_bytes'];
        } elseif ($stop==='torn') {
            check($range['table_rows']===45056 && $range['reused_bytes']===$prefix && filesize($path)>$result['bytes'],'torn checkpoint');
            // Damage an acknowledged range; add a bogus unacknowledged tail.
            $file=fopen($path,'r+b');
            fseek($file,100);
            fwrite($file,"\x00");
            fclose($file);
            file_put_contents($path,"unconfirmed\n",FILE_APPEND);
        } else {
            check($range['table_rows']===98304 && $range['reused_bytes']>0 && $range['reused_bytes']<$prefix2,'repair');
            $source->query("UPDATE oc_a_ranges SET v='new' WHERE grp=12 AND id=9000000000000000000");
            check($source->affected_rows===1,'update');
            $source->query('DELETE FROM oc_a_ranges WHERE grp=32 AND id=9000000000000002301');
            check($source->affected_rows===1,'delete');
            $source->query("INSERT INTO oc_a_ranges VALUES(32,9000000000000002302,'new',0x00FF)");
            // Shortened stream: the final SQL must not retain bytes from a previous dump.
            $source->query("UPDATE oc_a_ranges SET v=NULL WHERE grp>=50 AND grp<65");
        }
        $prefix2=$range['confirmed_bytes'];
    }
}

function compareRanges(mysqli $source, mysqli $restored): int {
    $result=$source->query('SELECT COUNT(*),COUNT(DISTINCT grp,id) FROM probe.oc_a_ranges')->fetch_row();
    check($result===['100003','100003'],'unique count');
    foreach (['opencart'=>'probe','probe'=>'opencart'] as $a=>$b) {
        $bad=$source->query("SELECT COUNT(*) FROM $a.oc_a_ranges a LEFT JOIN $b.oc_a_ranges b USING(grp,id)
            WHERE b.id IS NULL OR NOT (BINARY a.v <=> BINARY b.v) OR NOT (a.b <=> b.b)")->fetch_row()[0];
        check($bad==='0','row mismatch');
    }
    check($source->query('SELECT COUNT(*) FROM oc_zz_heap')->fetch_row()[0]==='8193'
        && $restored->query('SELECT COUNT(*) FROM oc_zz_heap')->fetch_row()[0]==='8192','snapshot boundary');
    $source->query('DELETE FROM oc_zz_heap WHERE v=-1');
    check($source->affected_rows===1,'concurrent write');
    echo "PASS 100003 composite keys, missing=0 extra=0 duplicates=0 differing=0; concurrent insert excluded\n";
    return 100003;
}
