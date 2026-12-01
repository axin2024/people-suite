<?php

declare(strict_types=1);

use PeopleSuite\Access;
use PeopleSuite\Database;
use PeopleSuite\StoreCosting;

require dirname(__DIR__).'/src/bootstrap.php';
$db=Database::connect();
if (!str_starts_with($db->row('SELECT DATABASE() AS db')['db'],'hcm_test_')) {exit(2);}
[$group,$company,$account,$review]=array_map('intval',array_slice($argv,1,4));
$result=(new StoreCosting($db))->post(new Access($db,$group,$account),$company,$review,$argv[5]);
echo json_encode($result,JSON_THROW_ON_ERROR);
