<?php
/**
 * This code is licensed under AGPLv3 license or Afterlogic Software License
 * if commercial version of the product was purchased.
 * For full statements of the licenses see LICENSE-AFTERLOGIC and LICENSE-AGPL3 files.
 */

namespace Aurora\Modules\PersonalFiles\Classes;

use Afterlogic\DAV\Constants;
use Afterlogic\DAV\FS\Local\Personal\Directory;
use Aurora\Modules\Core\Models\User;
use Aurora\System\Api;
use Aurora\System\Utils;
use FilesystemIterator;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use Throwable;

class TrashCleanup
{
    private const TABLE = 'personal_files_trash_cleanup';

    public function run(string $dataPath, string $trashFolder, int $cutoff): bool
    {
        if (!method_exists(Directory::class, 'mutateResourceDataFile')) {
            throw new RuntimeException('Personal files trash cleanup requires DAV metadata locking');
        }
        $dataPath = rtrim($dataPath, '/\\');
        $lock = fopen($dataPath . '/personalfiles-trash-cleanup.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Could not open the personal files trash cleanup lock');
        }

        try {
            if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                if ($wouldBlock) {
                    return true;
                }
                throw new RuntimeException('Could not lock personal files trash cleanup');
            }

            $storagePath = $dataPath . Constants::FILESTORAGE_PATH_ROOT . Constants::FILESTORAGE_PATH_PERSONAL;
            $success = true;
            User::query()
                ->useWritePdo()
                ->leftJoin(self::TABLE, self::TABLE . '.UserId', '=', 'core_users.Id')
                ->select('core_users.Id', 'core_users.UUID', 'core_users.PublicId', self::TABLE . '.Items', self::TABLE . '.StagingName')
                ->chunkById(100, function ($users) use ($storagePath, $trashFolder, $cutoff, &$success) {
                    foreach ($users as $user) {
                        try {
                            $this->cleanUser($user, $storagePath . '/' . $user->UUID, $trashFolder, $cutoff);
                        } catch (Throwable $exception) {
                            $success = false;
                            Api::LogException($exception);
                        }
                    }
                }, 'core_users.Id', 'Id');

            return $success;
        } finally {
            fclose($lock);
        }
    }

    private function cleanUser(User $user, string $userPath, string $trashFolder, int $cutoff): void
    {
        $trashPath = $userPath . '/' . $trashFolder;
        if (is_link($userPath) || is_link($trashPath)) {
            throw new RuntimeException('Refusing to clean a symlinked personal files trash directory');
        }

        $stagingName = $user->getAttribute('StagingName');
        if ($stagingName !== null) {
            $this->removeStagedMetadata($trashPath . '/' . $stagingName);
        }

        $expired = $this->getExpiredItems($trashPath, $cutoff);
        $journalItems = $user->getAttribute('Items');
        if ($expired === [] && $journalItems === null) {
            return;
        }

        $pending = $journalItems === null ? [] : json_decode($journalItems, true, 512, JSON_THROW_ON_ERROR);
        $stagingName ??= '.sabredav-cleanup-' . bin2hex(random_bytes(16));
        if ($expired !== []) {
            // Commit the recovery record before the first filesystem change.
            $pending = array_unique(array_merge($pending, array_keys($expired), array_values(array_filter($expired))));
            Capsule::table(self::TABLE)->updateOrInsert(
                ['UserId' => $user->Id],
                [
                    'Items' => json_encode(array_values($pending), JSON_THROW_ON_ERROR),
                    'StagingName' => $stagingName,
                ]
            );
        }

        $trash = new Directory($trashPath);
        foreach ($expired as $name => $history) {
            $name = (string) $name;
            if ($this->isExpired($trashPath . '/' . $name, $cutoff)) {
                if ($history !== null && is_dir($trashPath . '/' . $history) && !is_link($trashPath . '/' . $history)) {
                    $this->deleteItem($trash, $history, $user->PublicId);
                }
                $this->deleteItem($trash, $name, $user->PublicId);
            }
        }

        $this->removeDeletedMetadata($trash, $pending, $trashPath . '/' . $stagingName);
        $usedSpace = (int) Utils::GetDirectorySize($userPath)['size'];
        $connection = Capsule::connection();
        $connection->transaction(function () use ($user, $usedSpace) {
            $userQuery = User::query();
            $userQuery->lockForUpdate();
            /** @var User $currentUser */
            $currentUser = $userQuery->findOrFail($user->Id);
            $currentUser->setExtendedProp('PersonalFiles::UsedSpace', $usedSpace);
            if (!$currentUser->save()) {
                throw new RuntimeException('Could not save personal files used space');
            }
            Capsule::table(self::TABLE)->where('UserId', $user->Id)->delete();
        });
    }

    private function getExpiredItems(string $trashPath, int $cutoff): array
    {
        $expired = [];
        if (is_dir($trashPath)) {
            foreach (new FilesystemIterator($trashPath, FilesystemIterator::SKIP_DOTS) as $entry) {
                $name = $entry->getFilename();
                if ($name === '.sabredav' || ($entry->isDir() && str_ends_with(strtolower($name), '.hist'))) {
                    continue;
                }

                $path = $entry->getPathname();
                if ($this->isExpired($path, $cutoff)) {
                    $expired[$name] = $entry->isFile() && is_dir($path . '.hist') && !is_link($path . '.hist')
                        ? $name . '.hist'
                        : null;
                }
            }
        }
        return $expired;
    }

    private function isExpired(string $path, int $cutoff): bool
    {
        clearstatcache(true, $path);
        if (is_link($path) || (!is_file($path) && !is_dir($path))) {
            return false;
        }
        $mtime = @filemtime($path);
        return $mtime && $mtime <= $cutoff;
    }

    private function deleteItem(Directory $trash, string $name, string $publicId): void
    {
        // DAV's per-node delete also rewrites metadata and recalculates space.
        // Keep its share and favorite cleanup, and handle metadata and space once per user.
        $node = $trash->getLocalChild($name);
        $node->setUser($publicId);
        $node->deleteShares();
        $node->deleteFavorites();

        $path = $node->getPath();
        if (is_dir($path) && !is_link($path)) {
            (new Filesystem())->deleteDirectory($path);
        } else {
            (new Filesystem())->delete($path);
        }
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException('Could not remove an expired personal files trash item');
        }
    }

    private function removeDeletedMetadata(Directory $trash, array $pending, string $temporary): void
    {
        $trashPath = $trash->getPath();
        $metadataPath = $trashPath . '/.sabredav';
        if (!is_file($metadataPath) || is_link($metadataPath)) {
            return;
        }

        $trash->mutateResourceDataFile(
            $metadataPath,
            function (array $metadata) use ($trashPath, $pending) {
                foreach ($pending as $name) {
                    $path = $trashPath . '/' . $name;
                    clearstatcache(true, $path);
                    if (!file_exists($path) && !is_link($path)) {
                        unset($metadata[$name]);
                    }
                }
                return $metadata;
            },
            function (string $contents) use ($metadataPath, $temporary) {
                $this->replaceMetadata($metadataPath, $temporary, $contents);
            }
        );
    }

    private function replaceMetadata(string $path, string $temporary, string $contents): void
    {
        $output = fopen($temporary, 'xb');
        if ($output === false) {
            throw new RuntimeException('Could not create temporary personal files trash metadata');
        }
        try {
            try {
                $permissions = fileperms($path);
                if ($permissions === false || !chmod($temporary, $permissions & 0777)
                    || fwrite($output, $contents) !== strlen($contents) || !fflush($output)) {
                    throw new RuntimeException('Could not write personal files trash metadata');
                }
            } finally {
                fclose($output);
            }
            if (!rename($temporary, $path)) {
                throw new RuntimeException('Could not replace personal files trash metadata');
            }
        } finally {
            $this->removeStagedMetadata($temporary);
        }
    }

    private function removeStagedMetadata(string $path): void
    {
        if ((is_file($path) || is_link($path)) && !unlink($path)) {
            throw new RuntimeException('Could not remove temporary personal files trash metadata');
        }
    }
}
