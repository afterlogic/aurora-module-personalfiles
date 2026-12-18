<?php
/**
 * This code is licensed under AGPLv3 license or Afterlogic Software License
 * if commercial version of the product was purchased.
 * For full statements of the licenses see LICENSE-AFTERLOGIC and LICENSE-AGPL3 files.
 */

namespace Aurora\Modules\PersonalFiles;

use Aurora\Modules\PersonalFiles\Classes\TrashCleanup;
use Aurora\System\Api;

if (PHP_SAPI !== 'cli') {
    exit("Use the console for running this script");
}

require_once \dirname(__file__) . "/../../../system/autoload.php";
Api::Init(true);

$period = Module::getInstance()->getConfig('TrashFilesLifetimeDays', 1);
$cutoff = time() - (int) $period * 86400;
exit((new TrashCleanup())->run(Api::DataPath(), Module::$sTrashFolder, $cutoff) ? 0 : 1);
