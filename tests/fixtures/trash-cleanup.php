<?php

namespace Aurora\Modules\PersonalFiles\Tests\Fixtures {
    class TrashCleanupApi
    {
        public static function Init($grantAdminPrivileges) {}

        public static function DataPath()
        {
            return $GLOBALS['trashCleanupTestPath'];
        }

        public static function GetModule($name)
        {
            return null;
        }

        public static function LogException($exception)
        {
            fwrite(STDERR, (string) $exception);
        }
    }

    class TrashCleanupModule
    {
        public static $sTrashFolder = '.trash';

        public static function getInstance()
        {
            return new self();
        }

        public function getConfig($key, $default)
        {
            return $default;
        }
    }
}

namespace Aurora\Modules\PersonalFiles\Classes {
    function rename($from, $to)
    {
        $dataPath = \Aurora\System\Api::DataPath();
        if ($to === $dataPath . '/files/private/test-user/.trash/.sabredav') {
            if ($GLOBALS['trashCleanupTestMode'] === 'crash-before-metadata') {
                exit(75);
            }
            if ($GLOBALS['trashCleanupTestMode'] === 'pause-before-metadata-replace') {
                touch($dataPath . '/cron-ready');
                $deadline = microtime(true) + 10;
                while (!file_exists($dataPath . '/resume-cron')) {
                    if (microtime(true) >= $deadline) {
                        throw new \RuntimeException('Timed out waiting to resume the cron');
                    }
                    usleep(10000);
                }
            }
        }
        return \rename($from, $to);
    }
}

namespace Afterlogic\DAV\FS {
    function flock($handle, $operation)
    {
        if ($GLOBALS['trashCleanupTestMode'] === 'webdav-proppatch' && $operation === LOCK_EX) {
            if (\flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                return true;
            }
            if ($wouldBlock) {
                touch(\Aurora\System\Api::DataPath() . '/webdav-waiting-for-lock');
            }
        }
        return \flock($handle, $operation);
    }
}

namespace Aurora\System {
    function opendir($path)
    {
        if ($GLOBALS['trashCleanupTestMode'] === 'crash-before-quota'
            && $path === Api::DataPath() . '/files/private/test-user') {
            exit(75);
        }
        return \opendir($path);
    }
}

namespace {
    use Afterlogic\DAV\FS\Local\Personal\File;
    use Aurora\Modules\PersonalFiles\Tests\Fixtures\TrashCleanupApi;
    use Aurora\Modules\PersonalFiles\Tests\Fixtures\TrashCleanupModule;
    use Illuminate\Database\Capsule\Manager as Capsule;
    use Sabre\DAV\PropPatch;

    $modulePath = dirname(__DIR__, 2);
    $root = dirname($modulePath, 2);
    require $root . '/vendor/autoload.php';
    require $root . '/system/autoload.php';
    require $modulePath . '/Classes/TrashCleanup.php';
    $davSource = getenv('PERSONALFILES_TEST_DAV_CHECKOUT');
    if ($davSource !== false) {
        require $davSource . '/lib/DAV/FS/PropertyStorageTrait.php';
    }

    $GLOBALS['trashCleanupTestPath'] = $argv[1];
    $GLOBALS['trashCleanupTestMode'] = $argv[2];
    class_alias(TrashCleanupApi::class, 'Aurora\System\Api');
    class_alias(TrashCleanupModule::class, 'Aurora\Modules\PersonalFiles\Module');

    if ($argv[2] === 'webdav-proppatch') {
        $file = new File($argv[1] . '/files/private/test-user/.trash/fresh.txt');
        $patch = new PropPatch(['Owner' => 'updated@example.test']);
        $file->propPatch($patch);
        exit($patch->commit() ? 0 : 1);
    }

    $database = new Capsule();
    $database->addConnection([
        'driver' => 'sqlite',
        'database' => $argv[1] . '/test.sqlite',
        'prefix' => 'au_',
        'foreign_key_constraints' => true,
    ]);
    $database->setAsGlobal();
    $database->bootEloquent();

    if ($argv[2] === 'setup') {
        require $root . '/modules/Core/Migrations/2021_05_28_000000_create_users_table.php';
        require $modulePath . '/Migrations/2026_12_18_000000_create_personal_files_trash_cleanup_table.php';
        (new CreateUsersTable())->up();
        (new CreatePersonalFilesTrashCleanupTable())->up();
        Capsule::table('core_users')->insert([
            'Id' => 1,
            'UUID' => 'test-user',
            'PublicId' => 'trash-test@example.test',
            'Properties' => json_encode(['PersonalFiles::UsedSpace' => 99999, 'OtherModule::Value' => 'keep']),
        ]);
        exit(0);
    }

    require $modulePath . '/Crons/remove_outdated_files_from_trash.php';
}
