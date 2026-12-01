<?php

declare(strict_types=1);

use PeopleSuite\Access;
use PeopleSuite\BusinessError;
use PeopleSuite\Database;
use PeopleSuite\Operations;
use PeopleSuite\StoreExchanges;

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require dirname(__DIR__).'/src/bootstrap.php';
    $db=Database::connect();
    if (!str_starts_with($db->row('SELECT DATABASE() AS db')['db'],'hcm_test_')) {exit(2);}
    $db->run("SET timestamp=UNIX_TIMESTAMP('2027-03-01 00:00:00')");
    [$group,$company,$account,$employee,$slot]=array_map('intval',array_slice($argv,1));
    fwrite(STDOUT,"ready\n");fflush(STDOUT);
    if (trim((string)fgets(STDIN))!=='claim') {exit(2);}
    try {
        $result=(new StoreExchanges($db,new Operations($db)))->claim(new Access($db,$group,$account),$company,$slot,'concurrent-claim',$employee);
    } catch (BusinessError $error) {$result=['error'=>$error->reason];}
    echo json_encode($result,JSON_THROW_ON_ERROR);
    exit;
}

function raceStoreClaims(int $group,int $company,int $slot,array $candidates):array
{
    $children=[];$results=[];
    try {
        foreach ($candidates as [$actor,$employment]) {
            $child=proc_open([PHP_BINARY,__FILE__,$group,$company,$actor->accountId,$employment,$slot],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
            if (!is_resource($child)) {throw new RuntimeException('Could not start concurrent database client.');}
            $children[]=[$child,$pipes];
            if (trim((string)fgets($pipes[1]))!=='ready') {throw new RuntimeException(stream_get_contents($pipes[2]));}
        }
        foreach ($children as [,$pipes]) {fwrite($pipes[0],"claim\n");fflush($pipes[0]);}
        foreach ($children as [,$pipes]) {
            $response=stream_get_contents($pipes[1]);
            if ($response==='') {throw new RuntimeException(stream_get_contents($pipes[2]));}
            $results[]=json_decode($response,true,flags:JSON_THROW_ON_ERROR);
        }
    } finally {
        foreach ($children as [$child,$pipes]) {foreach ($pipes as $pipe) {fclose($pipe);}proc_close($child);}
    }
    return $results;
}
