<?php
/**
 * This code is licensed under AGPLv3 license or Afterlogic Software License
 * if commercial version of the product was purchased.
 * For full statements of the licenses see LICENSE-AFTERLOGIC and LICENSE-AGPL3 files.
 */

namespace Aurora\Modules\PersonalFiles;

use Afterlogic\DAV\Constants;
use Afterlogic\DAV\FS\Directory;
use Afterlogic\DAV\FS\File;
use Afterlogic\DAV\FS\Shared\File as SharedFile;
use Afterlogic\DAV\FS\Shared\Directory as SharedDirectory;
use Afterlogic\DAV\Server;
use Aurora\Api;
use Aurora\Modules\Core\Module as CoreModule;
use Aurora\Modules\Files\Classes\FileItem;
use Aurora\Modules\Files\Enums\ErrorCodes;
use Aurora\Modules\Files\Module as FilesModule;
use Aurora\Modules\Files\Models\FavoriteFile;
use Aurora\System\Exceptions\ApiException;

/**
 * @license https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0
 * @license https://afterlogic.com/products/common-licensing Afterlogic Software License
 * @copyright Copyright (c) 2023, Afterlogic Corp.

 * @property Settings $oModuleSettings
 *
 * @package Modules
 */
class Module extends \Aurora\System\Module\AbstractModule
{
    protected static $sStorageType = 'personal';
    protected static $sTrashStorageType = 'trash';
    protected static $sFavoritesStorageType = 'favorites';
    protected static $iStorageOrder = 0;

    /**
     * Indicates if it's allowed to move files/folders to this storage.
     * @var boolean
     */
    protected static $bIsDroppable = true;

    protected $oBeforeDeleteUserRootPath = '';
    protected $oBeforeDeleteUser = null;
    public static $sTrashFolder = '.trash';

    /**
     *
     * @var \Aurora\Modules\PersonalFiles\Manager
     */
    public $oManager = null;

    /**
     *
     * @var \Aurora\Modules\Min\Module
     */
    protected $oMinModuleDecorator = null;

    public function getManager()
    {
        if ($this->oManager === null) {
            $this->oManager = new Manager($this);
        }

        return $this->oManager;
    }

    /**
     * @return Module
     */
    public static function getInstance()
    {
        return parent::getInstance();
    }

    /**
     * @return Settings
     */
    public function getModuleSettings()
    {
        return $this->oModuleSettings;
    }

    /**
     * Initializes Files Module.
     *
     * @ignore
     */
    public function init()
    {
        ini_set('default_charset', 'UTF-8'); //support for cyrillic characters in file names

        $this->subscribeEvent('Files::GetFile', array($this, 'onGetFile'));
        $this->subscribeEvent('Files::CreateFile', array($this, 'onCreateFile'));
        $this->subscribeEvent('Files::GetLinkType', array($this, 'onGetLinkType'));
        $this->subscribeEvent('Files::CheckUrl', array($this, 'onCheckUrl'));

        $this->subscribeEvent('Files::GetStorages::after', array($this, 'onAfterGetStorages'));
        $this->subscribeEvent('Files::UploadFile::before', array($this, 'onBeforeUploadFile'));
        $this->subscribeEvent('Files::GetFileInfo::after', array($this, 'onAfterGetFileInfo'), 10);
        $this->subscribeEvent('Files::GetItems::before', [$this, 'onBeforeGetItems']);
        $this->subscribeEvent('Files::GetItems', array($this, 'onGetItems'));
        $this->subscribeEvent('Files::CreateFolder::after', array($this, 'onAfterCreateFolder'));
        $this->subscribeEvent('Files::Copy::after', array($this, 'onAfterCopy'));
        $this->subscribeEvent('Files::Move::after', array($this, 'onAfterMove'));
        $this->subscribeEvent('Files::Rename::after', array($this, 'onAfterRename'));
        $this->subscribeEvent('Files::Delete::after', array($this, 'onAfterDelete'));
        $this->subscribeEvent('Files::Restore::after', array($this, 'onAfterRestore'));
        $this->subscribeEvent('Files::GetQuota::before', array($this, 'onBeforeGetQuota'));
        $this->subscribeEvent('Files::GetQuota::after', array($this, 'onAfterGetQuota'));
        $this->subscribeEvent('Files::CreateLink::after', array($this, 'onAfterCreateLink'));
        $this->subscribeEvent('Files::CreatePublicLink::after', array($this, 'onAfterCreatePublicLink'));
        $this->subscribeEvent('Files::GetFileContent::after', array($this, 'onAfterGetFileContent'));
        $this->subscribeEvent('Files::IsFileExists::after', array($this, 'onAfterIsFileExists'));
        $this->subscribeEvent('Files::PopulateFileItem::after', array($this, 'onAfterPopulateFileItem'));
        $this->subscribeEvent('Files::CheckQuota::after', array($this, 'onAfterCheckQuota'));
        $this->subscribeEvent('Files::DeletePublicLink::after', array($this, 'onAfterDeletePublicLink'));
        $this->subscribeEvent('Files::GetSubModules::after', array($this, 'onAfterGetSubModules'));
        $this->subscribeEvent('Files::UpdateExtendedProps::after', array($this, 'onAfterUpdateExtendedProps'));
        $this->subscribeEvent('Files::GetExtendedProps::after', array($this, 'onAfterGetExtendedProps'));

        $this->subscribeEvent('Core::DeleteUser::before', array($this, 'onBeforeDeleteUser'));
        $this->subscribeEvent('Core::DeleteUser::after', array($this, 'onAfterDeleteUser'));

        $this->subscribeEvent('Files::GetNonExistentFileName::after', array($this, 'onAfterGetNonExistentFileName'));

        $this->subscribeEvent('Files::GetAccessInfoForPath::after', array($this, 'onAfterGetAccessInfoForPath'));
    }

    /**
     * Obtains list of module settings.
     *
     * @return array
     */
    public function GetSettings()
    {
        Api::checkUserRoleIsAtLeast(\Aurora\System\Enums\UserRole::NormalUser);

        return array(
            'UserSpaceLimitMb' => $this->getUserSpaceLimitMb(),
        );
    }

    /**
     * Updates module's settings - saves them to config.json file.
     *
     * @param int $UserSpaceLimitMb User space limit setting in Mb.
     * @return bool
     */
    public function UpdateSettings($UserSpaceLimitMb)
    {
        Api::checkUserRoleIsAtLeast(\Aurora\System\Enums\UserRole::TenantAdmin);

        FilesModule::getInstance()->setConfig('UserSpaceLimitMb', $UserSpaceLimitMb);
        return (bool) FilesModule::getInstance()->saveModuleConfig();
    }

    public function UpdateUsedSpace()
    {
        $iResult = 0;
        Api::checkUserRoleIsAtLeast(\Aurora\System\Enums\UserRole::NormalUser);
        $oUser = Api::getAuthenticatedUser();

        if ($oUser) {
            $iResult = $this->getManager()->getUserSpaceUsed($oUser->PublicId, [\Aurora\System\Enums\FileStorageType::Personal]);
            $oUser->setExtendedProp('PersonalFiles::UsedSpace', $iResult);
            $oUser->save();
        }

        return $iResult;
    }

    /**
    * Returns Min module decorator.
    *
    * @return \Aurora\System\Module\Decorator
    */
    private function getMinModuleDecorator()
    {
        return Api::GetModuleDecorator('Min');
    }

    /**
     * Checks if storage type is personal.
     *
     * @param string $Type Storage type.
     * @return bool
     */
    protected function checkStorageType($Type)
    {
        return $Type === static::$sStorageType;
    }

    /**
     * Resolves a user-submitted URL's host to a single IP and validates it's safe to fetch:
     * http(s) only, and a public (non-private, non-reserved) IP address. Guards against SSRF
     * via dangerous schemes (file://, gopher://, ...) or requests to internal/link-local
     * network targets (e.g. cloud metadata endpoints, LAN services).
     *
     * Returns the resolved IP so the caller can pin curl to it (see pinCurlToResolvedHost())
     * instead of letting curl resolve the host again at connect time -- resolving twice would
     * let an attacker who controls the host's DNS answer safely for this check and then point
     * at an internal address for the actual request (DNS rebinding).
     *
     * @param string $sUrl
     * @return string|null The resolved IP, or null if the URL isn't safe to fetch.
     */
    protected function resolveSafeIp($sUrl)
    {
        $aParts = \parse_url((string) $sUrl);
        if (!isset($aParts['scheme'], $aParts['host']) || !\in_array(\strtolower($aParts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        $sHost = $aParts['host'];
        if (\filter_var($sHost, FILTER_VALIDATE_IP)) {
            $sIp = $sHost;
        } else {
            $sIp = \gethostbyname($sHost);
            if ($sIp === $sHost) {
                // Could not resolve the host.
                return null;
            }
        }

        return \Aurora\System\Utils::IsPublicIpAddress($sIp) ? $sIp : null;
    }

    /**
     * Tells whether a user-submitted URL is safe to fetch server-side. See resolveSafeIp().
     *
     * @param string $sUrl
     * @return bool
     */
    protected function isUrlSafeToFetch($sUrl)
    {
        return $this->resolveSafeIp($sUrl) !== null;
    }

    /**
     * Pins a curl handle to $sIp for $sUrl's host via CURLOPT_RESOLVE, so curl connects to
     * exactly the address that was validated by resolveSafeIp() instead of resolving the host
     * again itself. The Host header, TLS SNI and certificate check still use the original
     * hostname, so this doesn't affect HTTPS validation.
     *
     * @param resource|object $oCurl
     * @param string $sUrl
     * @param string $sIp
     * @return void
     */
    protected function pinCurlToResolvedHost($oCurl, $sUrl, $sIp)
    {
        $aParts = \parse_url((string) $sUrl);
        $sHost = $aParts['host'] ?? '';
        $iPort = $aParts['port'] ?? (\strtolower($aParts['scheme'] ?? '') === 'https' ? 443 : 80);
        $sTarget = false !== \strpos($sIp, ':') ? '[' . $sIp . ']' : $sIp; // bracket IPv6 addresses

        \curl_setopt($oCurl, CURLOPT_RESOLVE, [$sHost . ':' . $iPort . ':' . $sTarget]);
    }

    /**
     * Returns HTML title for specified URL.
     * @param string $sUrl
     * @return string
     */
    protected function getHtmlTitle($sUrl)
    {
        return $this->getHtmlTitleAndInfo($sUrl)['title'];
    }

    /**
     * Fetches $sUrl once and returns both its HTML <title> and the same size/code info
     * GetRemoteFileInfo() would report -- used when the URL is already known to be HTML (from
     * its own extension), so onCheckUrl() doesn't need a separate metadata-only probe before
     * the full GET it was going to make anyway to read the title.
     *
     * @param string $sUrl
     * @return array{title: string, size: int, code: int}
     */
    protected function getHtmlTitleAndInfo($sUrl)
    {
        $aResult = ['title' => '', 'size' => 0, 'code' => 0];

        $sIp = $this->resolveSafeIp($sUrl);
        if ($sIp === null) {
            return $aResult;
        }

        $oCurl = curl_init();
        \curl_setopt_array($oCurl, array(
            CURLOPT_URL => $sUrl,
            CURLOPT_FOLLOWLOCATION => false, // avoid redirect-based SSRF bypass of the checks above
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_ENCODING => '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_AUTOREFERER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 5,
        ));
        $this->pinCurlToResolvedHost($oCurl, $sUrl, $sIp);
        $sContent = curl_exec($oCurl);
        $aInfo = curl_getinfo($oCurl);

        if ($aInfo) {
            $aResult['code'] = (int) ($aInfo['http_code'] ?? 0);
            $aResult['size'] = isset($aInfo['download_content_length']) && $aInfo['download_content_length'] > 0
                ? (int) $aInfo['download_content_length']
                : (\is_string($sContent) ? \strlen($sContent) : 0);
        }

        if (\is_string($sContent)) {
            preg_match('/<title>(.*?)<\/title>/s', $sContent, $aTitle);
            $aResult['title'] = isset($aTitle[1]) ? trim($aTitle[1]) : '';
        }

        return $aResult;
    }

    /**
     * Checks if file name is allowed.
     *
     * @param string $FileName
     *
     * @return bool
     */
    protected function isFileAllowed($FileName)
    {
        $forbiddenFileList = [
            '.sabredav',
            '.htaccess',
            '.htpasswd',
            '.env',
            '.git',
            '.svn',
            'web.config',
            'php.ini',
            '.user.ini',
        ];

        $FileName = \trim(\MailSo\Base\Utils::ClearFileName($FileName));

        // Case-insensitive so e.g. ".HTACCESS" can't slip past the list on a
        // case-insensitive filesystem/web server.
        $result = !in_array(\strtolower($FileName), $forbiddenFileList);

        return  $result;
    }

    protected function getTrashPath($sPath)
    {
        return '/' . self::$sTrashFolder . \ltrim($sPath);
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onBeforeGetItems(&$aArgs, &$mResult)
    {
        if ($this->getConfig('AllowTrash', true) && $aArgs['Type'] === self::$sTrashStorageType) {
            $aArgs['Type'] = \Aurora\System\Enums\FileStorageType::Personal;
            $aArgs['Path'] = $this->getTrashPath($aArgs['Path']);

            if (!FilesModule::Decorator()->IsFileExists($aArgs['UserId'], \Aurora\System\Enums\FileStorageType::Personal, '', self::$sTrashFolder)) {
                FilesModule::Decorator()->CreateFolder($aArgs['UserId'], \Aurora\System\Enums\FileStorageType::Personal, '', self::$sTrashFolder);
            }
        }
    }

    /**
     * Puts file content to $mResult.
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onGetFile($aArgs, &$mResult)
    {
        if ($this->checkStorageType($aArgs['Type'])) {
            $UserId = $aArgs['UserId'];

            $sUserPiblicId = Api::getUserPublicIdById($UserId);
            $iOffset = isset($aArgs['Offset']) ? $aArgs['Offset'] : 0;
            $iChunkSizet = isset($aArgs['ChunkSize']) ? $aArgs['ChunkSize'] : 0;

            try {
                $mResult = $this->getManager()->getFile($sUserPiblicId, $aArgs['Type'], $aArgs['Path'], $aArgs['Id'], $iOffset, $iChunkSizet);
            } catch (\Sabre\DAV\Exception\NotFound $oEx) {
                $mResult = false;
                //				echo(\Aurora\System\Managers\Response::GetJsonFromObject('Json', \Aurora\System\Managers\Response::FalseResponse(__METHOD__, 404, 'Not Found')));
                $this->oHttp->StatusHeader(404);
                exit;
            }

            return true;
        }
    }

    /**
     * Creates file.
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onCreateFile($aArgs, &$mResult)
    {
        if ($this->checkStorageType($aArgs['Type'])) {
            if (!self::isFileAllowed($aArgs['Name'])) {
                throw new \Aurora\System\Exceptions\ApiException(\Aurora\System\Notifications::CanNotUploadFileErrorData);
            }

            $UserId = $aArgs['UserId'];
            Api::CheckAccess($UserId);

            $currentUser = Server::getUser();
            Server::setUser(Api::getUserPublicIdById($UserId));
            $mResult = $this->getManager()->createFile(
                Api::getUserPublicIdById($UserId),
                isset($aArgs['Type']) ? $aArgs['Type'] : null,
                isset($aArgs['Path']) ? $aArgs['Path'] : null,
                isset($aArgs['Name']) ? $aArgs['Name'] : null,
                isset($aArgs['Data']) ? $aArgs['Data'] : null,
                isset($aArgs['Overwrite']) ? $aArgs['Overwrite'] : null,
                isset($aArgs['RangeType']) ? $aArgs['RangeType'] : null,
                isset($aArgs['Offset']) ? $aArgs['Offset'] : null,
                isset($aArgs['ExtendedProps']) ? $aArgs['ExtendedProps'] : null
            );
            Server::setUser($currentUser);

            self::Decorator()->UpdateUsedSpace();
            return $mResult;
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onGetLinkType($aArgs, &$mResult)
    {
        $mResult = '';
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onCheckUrl($aArgs, &$mResult)
    {
        $iUserId = Api::getAuthenticatedUserId();

        if ($iUserId) {
            if (!empty($aArgs['Url'])) {
                $sUrl = $aArgs['Url'];
                if ($sUrl && $this->isUrlSafeToFetch($sUrl)) {
                    $sFileName = basename($sUrl);
                    $sFileExtension = \Aurora\System\Utils::GetFileExtension($sFileName);

                    if ($sFileExtension === 'htm' || $sFileExtension === 'html') {
                        // Already known to be HTML from the URL itself -- fetch title and
                        // size/code together in the one full GET this needs anyway, instead of
                        // a metadata-only probe followed by a second full GET for the title.
                        $aHtmlInfo = $this->getHtmlTitleAndInfo($sUrl);
                        if ($aHtmlInfo['code'] > 0) {
                            $mResult['Name'] = strlen($aHtmlInfo['title']) > 0 ? $aHtmlInfo['title'] : urldecode($sFileName);
                            $mResult['Size'] = $aHtmlInfo['size'];
                        }
                    } else {
                        $aRemoteFileInfo = \Aurora\System\Utils::GetRemoteFileInfo($sUrl);
                        if ((int)$aRemoteFileInfo['code'] > 0) {
                            if (empty($sFileExtension)) {
                                $sFileExtension = \Aurora\System\Utils::GetFileExtensionFromMimeContentType($aRemoteFileInfo['content-type']);
                                $sFileName .= '.' . $sFileExtension;

                                if ($sFileExtension === 'htm' || $sFileExtension === 'html') {
                                    // The extension only became known from content-type, so
                                    // there was no way to have skipped the metadata-only probe
                                    // above without doing a full GET for every non-HTML URL too
                                    // -- this remaining case still needs a second request.
                                    $sTitle = $this->getHtmlTitle($sUrl);
                                }
                            }

                            $mResult['Name'] = isset($sTitle) && strlen($sTitle) > 0 ? $sTitle : urldecode($sFileName);
                            $mResult['Size'] = $aRemoteFileInfo['size'];
                        }
                    }
                }
            }
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param \Aurora\Modules\Files\Classes\FileItem $oItem
     * @return bool
     */
    public function onAfterPopulateFileItem($aArgs, &$oItem)
    {
        if ($oItem->IsLink) {
            $sFileName = basename($oItem->LinkUrl);
            $sFileExtension = \Aurora\System\Utils::GetFileExtension($sFileName);
            if ($sFileExtension === 'htm' || $sFileExtension === 'html') {
                //				$oItem->Name = $this->getHtmlTitle($oItem->LinkUrl);
                return true;
            }
        }

        return false;
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onBeforeDeleteUser($aArgs, &$mResult)
    {
        if (isset($aArgs['UserId'])) {
            $this->oBeforeDeleteUser = Api::getUserById($aArgs['UserId']);
            if ($this->oBeforeDeleteUser) {
                $this->oBeforeDeleteUserRootPath = $this->getManager()->oStorage->getRootPath($this->oBeforeDeleteUser->PublicId, \Aurora\System\Enums\FileStorageType::Personal, true);
            }
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterDeleteUser($aArgs, $mResult)
    {
        if ($mResult && !empty($this->oBeforeDeleteUserRootPath)) {
            \Aurora\System\Utils::RecRmdir($this->oBeforeDeleteUserRootPath);
            $this->oBeforeDeleteUserRootPath = '';
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterGetStorages($aArgs, &$mResult)
    {
        array_unshift($mResult, [
            'Type' => static::$sStorageType,
            'DisplayName' => $this->i18N('LABEL_STORAGE'),
            'IsExternal' => false,
            'Order' => static::$iStorageOrder,
            'IsDroppable' => static::$bIsDroppable
        ]);

        if (FilesModule::getInstance()->getConfig('AllowTrash', true) && $this->checkStorageType(\Aurora\System\Enums\FileStorageType::Personal)) {
            array_unshift($mResult, [
                'Type' => self::$sTrashStorageType,
                'DisplayName' => $this->i18N('LABEL_TRASH_STORAGE'),
                'IsExternal' => false,
                'Order' => 999,
                'IsDroppable' => false
            ]);
        }
        if (FilesModule::getInstance()->getConfig('AllowFavorites', true) && $this->checkStorageType(\Aurora\System\Enums\FileStorageType::Personal)) {
            array_unshift($mResult, [
                'Type' => self::$sFavoritesStorageType,
                'DisplayName' => $this->i18N('LABEL_FAVORITES_STORAGE'),
                'IsExternal' => false,
                'Order' => 998,
                'IsDroppable' => false
            ]);
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterGetSubModules($aArgs, &$mResult)
    {
        array_unshift($mResult, 'local.' . static::$sStorageType);
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onGetItems($aArgs, &$mResult)
    {
        if ($this->checkStorageType($aArgs['Type'])) {
            $UserId = $aArgs['UserId'];
            Api::CheckAccess($UserId);

            $sUserPiblicId = Api::getUserPublicIdById($UserId);
            $sHash = isset($aArgs['PublicHash']) ? $aArgs['PublicHash'] : null;
            $bIsShared = isset($aArgs['Shared']) ? !!$aArgs['Shared'] : false;

            $files = $this->getManager()->getFiles(
                $sUserPiblicId,
                $aArgs['Type'],
                $aArgs['Path'],
                $aArgs['Pattern'],
                $sHash,
                $bIsShared
            );

            if ($aArgs['Path'] === '' && is_array($files)) {
                foreach ($files as $iKey => $oFileItem) {
                    if ($oFileItem instanceof FileItem && $oFileItem->IsFolder && $oFileItem->Name === self::$sTrashFolder) {
                        unset($files[$iKey]);
                    }
                }
            }

            $mResult = array_merge(
                $mResult,
                $files
            );
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterGetFileContent($aArgs, &$mResult)
    {
        $UserId = $aArgs['UserId'];
        Api::CheckAccess($UserId);

        $sUUID = Api::getUserPublicIdById($UserId);
        $Type = $aArgs['Type'];
        $Path = $aArgs['Path'];
        $Name = $aArgs['Name'];

        $mFile = $this->getManager()->getFile($sUUID, $Type, $Path, $Name);
        if (is_resource($mFile)) {
            $mResult = stream_get_contents($mFile);
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterGetFileInfo($aArgs, &$mResult)
    {
        if ($this->checkStorageType($aArgs['Type'])) {
            $UserId = $aArgs['UserId'];
            Api::CheckAccess($UserId);

            $sUserPiblicId = Api::getUserPublicIdById($UserId);
            $mResult = $this->getManager()->getFileInfo($sUserPiblicId, $aArgs['Type'], $aArgs['Path'], $aArgs['Id']);

            //			return true;
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterCreateFolder(&$aArgs, &$mResult)
    {
        $UserId = $aArgs['UserId'];
        Api::CheckAccess($UserId);
        $sUserPiblicId = Api::getUserPublicIdById($UserId);
        if ($this->checkStorageType($aArgs['Type'])) {
            $mResult = $this->getManager()->createFolder($sUserPiblicId, $aArgs['Type'], $aArgs['Path'], $aArgs['FolderName']);
            return true;
        }
    }

    /**
     * Tells whether a link's URL scheme is safe to store and later open. A naive prefix
     * check (e.g. substr === 'javascript:') is bypassable: browsers strip ASCII tab/CR/LF
     * from anywhere in a URL before parsing it (so "ja\tvascript:" still executes), and it
     * only ever covered one specific scheme, leaving data:/vbscript:/etc. wide open. Normalize
     * the same way a browser would and check the scheme against an allowlist instead.
     *
     * @param string $Link
     * @return bool
     */
    public static function isLinkSchemeAllowed($Link)
    {
        $sNormalized = \trim(\preg_replace('/[\x00-\x1F]/', '', (string) $Link));

        $sScheme = \parse_url($sNormalized, PHP_URL_SCHEME);
        if ($sScheme === null || $sScheme === false) {
            // No scheme - a relative/schemeless link, safe to store as-is.
            return true;
        }

        return \in_array(\strtolower($sScheme), ['http', 'https', 'ftp', 'mailto'], true);
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterCreateLink($aArgs, &$mResult)
    {
        Api::checkUserRoleIsAtLeast(\Aurora\System\Enums\UserRole::NormalUser);

        if ($this->checkStorageType($aArgs['Type'])) {
            $Type = $aArgs['Type'];
            $UserId = $aArgs['UserId'];
            $Path = $aArgs['Path'];
            $Name = $aArgs['Name'];
            $Link = $aArgs['Link'];

            Api::CheckAccess($UserId);

            if (!$this->isLinkSchemeAllowed($Link)) {
                throw new \Aurora\System\Exceptions\ApiException(\Aurora\System\Notifications::InvalidInputParameter);
            }

            $sUserPiblicId = Api::getUserPublicIdById($UserId);
            if ($this->checkStorageType($Type)) {
                $Name = \trim(\MailSo\Base\Utils::ClearFileName($Name));
                $mResult = $this->getManager()->createLink($sUserPiblicId, $Type, $Path, $Link, $Name);
                self::Decorator()->UpdateUsedSpace();
            }
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterDelete(&$aArgs, &$mResult)
    {
        $UserId = $aArgs['UserId'];
        Api::CheckAccess($UserId);
        if ($this->checkStorageType($aArgs['Type'])) {
            $mResult = false;

            $sUserPublicId = Api::getUserPublicIdById($UserId);
            foreach ($aArgs['Items'] as $key => $aItem) {
                try {
                    $oNode = Server::getNodeForPath(Constants::FILESTORAGE_PATH_ROOT . '/' . $aArgs['Type'] . '/' . $aItem['Path'] . '/' . $aItem['Name']);
                } catch (\Exception $oEx) {
                    Api::LogException($oEx);
                    throw new ApiException(ErrorCodes::NotFound, $oEx, "Node not found");
                }

                if (!$oNode) {
                    throw new ApiException(ErrorCodes::NotFound, null, "Node not found");
                }

                if ($oNode instanceof SharedFile || $oNode instanceof SharedDirectory) {
                    if (!$oNode->isInherited()) {
                        throw new ApiException(ErrorCodes::CantDeleteSharedItem);
                    }
                }

                $aPathItems = preg_split('/' . preg_quote('/', '/') . '/', \trim($aItem['Path'], '/'));
                $sFirstPath = isset($aPathItems[0]) ? $aPathItems[0] : '';

                // The item and everything inside it (if it's a folder) are removed from favorites
                $sFullPath = preg_replace('#/+#', '/', $aItem['Path'] . '/' . $aItem['Name']);
                FavoriteFile::where('IdUser', $UserId)
                    ->where('Type', $aArgs['Type'])
                    ->where(function ($oQuery) use ($sFullPath) {
                        $oQuery->where('FullPath', $sFullPath)
                            ->orWhere('FullPath', 'like', addcslashes($sFullPath, '\\%_') . '/%');
                    })
                    ->delete();

                if ($this->getConfig('AllowTrash', true) && $sFirstPath !== self::$sTrashFolder) {
                    $oNode->deleteShares();

                    if (!FilesModule::Decorator()->IsFileExists($aArgs['UserId'], \Aurora\System\Enums\FileStorageType::Personal, '', self::$sTrashFolder)) {
                        FilesModule::Decorator()->CreateFolder($aArgs['UserId'], \Aurora\System\Enums\FileStorageType::Personal, '', self::$sTrashFolder);
                    }
                    $sNewName = $this->getManager()->getNonExistentFileName(
                        $sUserPublicId,
                        \Aurora\System\Enums\FileStorageType::Personal,
                        '/' . self::$sTrashFolder,
                        $aItem['Name']
                    );
                    $aArgs['Files'][$key]['NewName'] = $sNewName;
                    $mResult = $this->getManager()->copy(
                        $sUserPublicId,
                        $aArgs['Type'],
                        \Aurora\System\Enums\FileStorageType::Personal,
                        $aItem['Path'],
                        '/' . self::$sTrashFolder,
                        $aItem['Name'],
                        $sNewName,
                        true
                    );
                    if ($mResult) {
                        $oNode = Server::getNodeForPath(Constants::FILESTORAGE_PATH_ROOT . '/' . \Aurora\System\Enums\FileStorageType::Personal . '/' . self::$sTrashFolder . '/' . $sNewName);
                        if ($oNode) {
                            $mExtendedProps = $oNode->getProperty('ExtendedProps');
                            $aExtendedProps = is_array($mExtendedProps) ? $mExtendedProps : [];
                            $aExtendedProps['TrashOriginalPath'] = $aItem['Path'] . '/' . $aItem['Name'];
                            $aExtendedProps['TrashOriginalType'] = $aArgs['Type'] ?? \Aurora\System\Enums\FileStorageType::Personal;

                            $oNode->setProperty('ExtendedProps', $aExtendedProps);
                        }
                    }
                } else {
                    Server::deleteNode('files/' . $aArgs['Type'] . '/' . $aItem['Path'] . '/' . $aItem['Name']);
                }

                $oItem = new FileItem();
                $oItem->Id = $aItem['Name'];
                $oItem->Name = $aItem['Name'];
                $oItem->TypeStr = $aArgs['Type'];
                $oItem->Path = $aItem['Path'];

                FilesModule::Decorator()->DeletePublicLink($UserId, $aArgs['Type'], $aItem['Path'], $aItem['Name']);
                \Aurora\System\Managers\Thumb::RemoveFromCache($UserId, $oItem->getHash(), $aItem['Name']);

                $mResult = true;
            }

            self::Decorator()->UpdateUsedSpace();
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterRestore(&$aArgs, &$mResult)
    {
        if (static::$sStorageType === \Aurora\System\Enums\FileStorageType::Personal) {
            $UserId = $aArgs['UserId'];
            $Items = $aArgs['Items'];

            $sUserPublicId = Api::getUserPublicIdById($UserId);
            $Files = [];
            foreach ($Items as $item) {
                $oNode = Server::getNodeForPath(Constants::FILESTORAGE_PATH_ROOT . '/personal/' . self::$sTrashFolder . '/' . $item);
                if ($oNode) {
                    $mExtendedProps = $oNode->getProperty('ExtendedProps');
                    $aExtendedProps = is_array($mExtendedProps) ? $mExtendedProps : [];
                    $originalPath = isset($aExtendedProps['TrashOriginalPath']) ? $aExtendedProps['TrashOriginalPath'] : false;
                    $originalType = isset($aExtendedProps['TrashOriginalType']) ? $aExtendedProps['TrashOriginalType'] : \Aurora\System\Enums\FileStorageType::Personal;
                    if ($originalPath === false) {
                        Api::Log('ERROR: The node \'' . $item . '\' has no original path');
                    } else {

                        list($toPath, $toOriginalName) = \Sabre\Uri\split($originalPath);
                        $toName = $this->getManager()->getNonExistentFileName(
                            $sUserPublicId,
                            $originalType,
                            $toPath,
                            $toOriginalName
                        );
                        $fileItem = [
                            'FromPath' => '/' . self::$sTrashFolder,
                            'FromName' => $item,
                            'ToPath' => $toPath,
                            'ToName' => $toName,
                            'ToOriginalName' => $toOriginalName,
                            'ToType' => $originalType
                        ];
                        $Files[] = $fileItem;
                    }
                }
            }

            $mResult = [];
            foreach ($Files as $aFileItem) {
                if ($this->getManager()->copy(
                    $sUserPublicId,
                    'personal',
                    $aFileItem['ToType'],
                    $aFileItem['FromPath'],
                    $aFileItem['ToPath'],
                    $aFileItem['FromName'],
                    $aFileItem['ToName'],
                    true
                )) {
                    $mResult[] = $aFileItem;
                }
            }
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterRename(&$aArgs, &$mResult)
    {
        if ($this->checkStorageType($aArgs['Type'])) {
            $UserId = $aArgs['UserId'];
            Api::CheckAccess($UserId);

            $sNewName = \trim(\MailSo\Base\Utils::ClearFileName($aArgs['NewName']));
            // $sNewName = $this->getManager()->getNonExistentFileName($sUserPiblicId, $aArgs['Type'], $aArgs['Path'], $sNewName);

            if (!self::isFileAllowed($aArgs['Name']) || !self::isFileAllowed($sNewName)) {
                throw new \Aurora\System\Exceptions\ApiException(\Aurora\System\Notifications::CanNotUploadFileErrorData);
            }

            $sUserPiblicId = Api::getUserPublicIdById($UserId);

            $bIsLink = isset($aArgs['IsLink']) ? $aArgs['IsLink'] : false;
            $mResult = $this->getManager()->rename($sUserPiblicId, $aArgs['Type'], $aArgs['Path'], $aArgs['Name'], $sNewName, $bIsLink);

            $sOldFullPath = preg_replace('#/+#', '/', $aArgs['Path'] . '/' . $aArgs['Name']);
            $sOldFullPath = $sOldFullPath === '/' ? '' : rtrim($sOldFullPath, '/');
            $sNewFullPath = preg_replace('#/+#', '/', $aArgs['Path'] . '/' . $sNewName);
            $sNewFullPath = $sNewFullPath === '/' ? '' : rtrim($sNewFullPath, '/');
            $sOldPrefix = $sOldFullPath . '/';
            FavoriteFile::where('IdUser', $UserId)
                ->where('Type', $aArgs['Type'])
                ->where('FullPath', $sOldFullPath)
                ->update(['FullPath' => $sNewFullPath]);
            /** @var \Illuminate\Database\Eloquent\Collection<int, FavoriteFile> $aFavorites */
            $aFavorites = FavoriteFile::where('IdUser', $UserId)
                ->where('Type', $aArgs['Type'])
                ->where('FullPath', 'like', $sOldPrefix . '%')
                ->get();
            foreach ($aFavorites as $favorite) {
                $favorite->FullPath = $sNewFullPath . substr($favorite->FullPath, strlen($sOldFullPath));
                $favorite->save();
            }
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterCopy(&$aArgs, &$mResult)
    {
        $UserId = $aArgs['UserId'];
        Api::CheckAccess($UserId);

        $sUserPiblicId = Api::getUserPublicIdById($UserId);

        if ($this->checkStorageType($aArgs['FromType'])) {
            foreach ($aArgs['Files'] as $aItem) {
                $bFolderIntoItself = isset($aItem['IsFolder']) && $aItem['IsFolder'] && $aArgs['ToPath'] === $aItem['FromPath'] . '/' . $aItem['Name'];
                if (!$bFolderIntoItself) {
                    $sNewName = isset($aItem['NewName']) ? $aItem['NewName'] : $aItem['Name'];
                    $mResult = $this->getManager()->copy(
                        $sUserPiblicId,
                        $aItem['FromType'],
                        $aArgs['ToType'],
                        $aItem['FromPath'],
                        $aArgs['ToPath'],
                        $aItem['Name'],
                        $this->getManager()->getNonExistentFileName(
                            $sUserPiblicId,
                            $aArgs['ToType'],
                            $aArgs['ToPath'],
                            $sNewName
                        )
                    );
                }
            }
            self::Decorator()->UpdateUsedSpace();
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterMove(&$aArgs, &$mResult)
    {
        if ($this->checkStorageType($aArgs['FromType'])) {
            $UserId = $aArgs['UserId'];
            Api::CheckAccess($UserId);

            $sUserPiblicId = Api::getUserPublicIdById($UserId);
            foreach ($aArgs['Files'] as $key => $aItem) {
                $bIntoItself = $aArgs['ToType'] . '/' . $aArgs['ToPath'] === $aItem['FromType'] . '/' . $aItem['FromPath'];

                if (!$bIntoItself) {
                    $sNewName = isset($aItem['NewName']) ? $aItem['NewName'] : $aItem['Name'];

                    if (!self::isFileAllowed(basename($sNewName))) {
                        throw new \Aurora\System\Exceptions\ApiException(\Aurora\System\Notifications::CanNotUploadFileErrorData);
                    }

                    $sNewName = $this->getManager()->getNonExistentFileName(
                        $sUserPiblicId,
                        $aArgs['ToType'],
                        $aArgs['ToPath'],
                        $sNewName
                    );
                    $aArgs['Files'][$key]['NewName'] = $sNewName;

                    $sOldFullPath = preg_replace('#/+#', '/', $aItem['FromPath'] . '/' . $aItem['Name']);
                    $sOldFullPath = $sOldFullPath === '/' ? '' : rtrim($sOldFullPath, '/');
                    $sNewFullPath = preg_replace('#/+#', '/', $aArgs['ToPath'] . '/' . $sNewName);
                    $sNewFullPath = $sNewFullPath === '/' ? '' : rtrim($sNewFullPath, '/');
                    $sOldPrefix = $sOldFullPath . '/';
                    FavoriteFile::where('IdUser', $UserId)
                        ->where('Type', $aItem['FromType'])
                        ->where('FullPath', $sOldFullPath)
                        ->update(['Type' => $aArgs['ToType'], 'FullPath' => $sNewFullPath]);
                    /** @var \Illuminate\Database\Eloquent\Collection<int, FavoriteFile> $aFavorites */
                    $aFavorites = FavoriteFile::where('IdUser', $UserId)
                        ->where('Type', $aItem['FromType'])
                        ->where('FullPath', 'like', $sOldPrefix . '%')
                        ->get();
                    foreach ($aFavorites as $favorite) {
                        $favorite->Type = $aArgs['ToType'];
                        $favorite->FullPath = $sNewFullPath . substr($favorite->FullPath, strlen($sOldFullPath));
                        $favorite->save();
                    }

                    $mResult = $this->getManager()->copy(
                        $sUserPiblicId,
                        $aItem['FromType'],
                        $aArgs['ToType'],
                        $aItem['FromPath'],
                        $aArgs['ToPath'],
                        $aItem['Name'],
                        $sNewName,
                        true
                    );
                } else {
                    throw new ApiException(ErrorCodes::CannotCopyOrMoveItemToItself);
                }
            }

            self::Decorator()->UpdateUsedSpace();
        }
    }

    protected function getUserSpaceLimitMb()
    {
        $iSpaceLimitMb = FilesModule::getInstance()->oModuleSettings->UserSpaceLimitMb;

        $iUserId = Api::getAuthenticatedUserId();
        $oUser = \Aurora\Api::getUserById($iUserId);

        if ($oUser) {
            $iSpaceLimitMb = $oUser->getExtendedProp('Files::UserSpaceLimitMb');
        }

        $aArgs = [
            'UserId' => $iUserId
        ];
        $this->broadcastEvent(
            'GetUserSpaceLimitMb',
            $aArgs,
            $iSpaceLimitMb
        );
        return $iSpaceLimitMb;
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onBeforeUploadFile(&$aArgs, &$mResult)
    {
        $Type = $aArgs['Type'] ?? null;
        if (
            in_array($Type, [self::$sFavoritesStorageType, self::$sTrashStorageType], true) &&
            $this->checkStorageType(\Aurora\System\Enums\FileStorageType::Personal)
        ) {
            Api::checkUserRoleIsAtLeast(\Aurora\System\Enums\UserRole::NormalUser);
            throw new ApiException(\Aurora\System\Notifications::AccessDenied);
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onBeforeGetQuota(&$aArgs, &$mResult)
    {
        if (
            ($this->getConfig('AllowTrash', true) && $aArgs['Type'] === self::$sTrashStorageType) ||
            ($this->getConfig('AllowFavorites', true) && $aArgs['Type'] === self::$sFavoritesStorageType)
        ) {
            $aArgs['Type'] = \Aurora\System\Enums\FileStorageType::Personal;
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterGetQuota($aArgs, &$mResult)
    {
        if ($this->checkStorageType($aArgs['Type'])) {
            $iSize = 0;

            $oUser = \Aurora\Api::getUserById($aArgs['UserId']);

            if ($oUser) {
                $iSize = null !== $oUser->getExtendedProp('PersonalFiles::UsedSpace') ? $oUser->getExtendedProp('PersonalFiles::UsedSpace') : 0;
            }

            $mResult = array(
                'Used' => (int) $iSize,
                'Limit' => $this->getUserSpaceLimitMb() * 1024 * 1024
            );
        }
    }

    /**
     * Creates public link for file or folder.
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterCreatePublicLink($aArgs, &$mResult)
    {
        if ($this->checkStorageType($aArgs['Type'])) {
            $UserId = (int) $aArgs['UserId'];
            $Type = $aArgs['Type'];
            $Path = $aArgs['Path'];
            $Name = $aArgs['Name'];
            $Size = $aArgs['Size'];
            $IsFolder = $aArgs['IsFolder'];

            Api::CheckAccess($UserId);

            Api::checkUserRoleIsAtLeast(\Aurora\System\Enums\UserRole::NormalUser);
            $sUserPiblicId = Api::getUserPublicIdById($UserId);
            $bFolder = (bool) $IsFolder;
            $mResult = $this->getManager()->createPublicLink($sUserPiblicId, $Type, $Path, $Name, $Size, $bFolder);
            self::Decorator()->UpdateUsedSpace();
        }
    }

    /**
     * Deletes public link from file or folder.
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterDeletePublicLink($aArgs, &$mResult)
    {
        if ($this->checkStorageType($aArgs['Type'])) {
            $UserId = $aArgs['UserId'];
            $Type = $aArgs['Type'];
            $Path = $aArgs['Path'];
            $Name = $aArgs['Name'];

            Api::CheckAccess($UserId);

            Api::checkUserRoleIsAtLeast(\Aurora\System\Enums\UserRole::NormalUser);

            $sUserPiblicId = Api::getUserPublicIdById($UserId);

            $mResult = $this->getManager()->deletePublicLink($sUserPiblicId, $Type, $Path, $Name);
            self::Decorator()->UpdateUsedSpace();
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterIsFileExists($aArgs, &$mResult)
    {
        if (isset($aArgs['Type']) && $this->checkStorageType($aArgs['Type'])) {
            $UserId = $aArgs['UserId'];
            Api::CheckAccess($UserId);

            $mResult = $this->getManager()->isFileExists(
                Api::getUserPublicIdById($UserId),
                $aArgs['Type'],
                $aArgs['Path'],
                $aArgs['Name']
            );
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterCheckQuota($aArgs, &$mResult)
    {
        $Type = $aArgs['Type'];
        if ($this->checkStorageType($Type)) {
            $sUserId = $aArgs['UserId'];
            $iSize = (int) $aArgs['Size'];
            $aQuota = FilesModule::Decorator()->GetQuota($sUserId, $Type);
            $Limit = (int) $aQuota['Limit'];
            $Used = (int) $aQuota['Used'];
            $mResult = !($Limit > 0 && $Used + $iSize > $Limit);
            return true;
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterUpdateExtendedProps(&$aArgs, &$mResult)
    {
        if ($this->checkStorageType($aArgs['Type'])) {
            $UserId = $aArgs['UserId'];
            Api::CheckAccess($UserId);
            $sUserPiblicId = Api::getUserPublicIdById($UserId);
            $mResult = $this->getManager()->updateExtendedProps(
                $sUserPiblicId,
                $aArgs['Type'],
                $aArgs['Path'],
                $aArgs['Name'],
                $aArgs['ExtendedProps']
            );
        }
    }

    /**
     * @ignore
     * @param array $aArgs Arguments of event.
     * @param mixed $mResult Is passed by reference.
     */
    public function onAfterGetExtendedProps(&$aArgs, &$mResult)
    {
        $bCorrectArgs = isset($aArgs['Type']) && isset($aArgs['Path']) && isset($aArgs['Name']);
        if ($bCorrectArgs && $this->checkStorageType($aArgs['Type'])) {
            $UserId = $aArgs['UserId'];
            Api::CheckAccess($UserId);
            $sUserPiblicId = Api::getUserPublicIdById($UserId);
            $mResult = $this->getManager()->getExtendedProps(
                $sUserPiblicId,
                $aArgs['Type'],
                $aArgs['Path'],
                $aArgs['Name']
            );
        }
    }

    public function onAfterGetNonExistentFileName(&$aArgs, &$mResult)
    {
        if ($this->checkStorageType($aArgs['Type'])) {
            $UserId = $aArgs['UserId'];
            Api::CheckAccess($UserId);
            $sUserPiblicId = Api::getUserPublicIdById($UserId);
            $mResult = $this->getManager()->getNonExistentFileName(
                $sUserPiblicId,
                $aArgs['Type'],
                $aArgs['Path'],
                $aArgs['Name'],
                $aArgs['WithoutGroup']
            );
        }
    }

    public function onAfterGetAccessInfoForPath(&$aArgs, &$mResult)
    {
        if ($this->checkStorageType($aArgs['Type'])) {
            $UserId = $aArgs['UserId'];
            Api::CheckAccess($UserId);
            $sUserPiblicId = Api::getUserPublicIdById($UserId);

            $aItems = [];
            $sPath = $aArgs['Path'];
            $aPaths = explode('/', $sPath);
            do {
                $oNode = Server::getNodeForPath('files/' . $aArgs['Type'] . '/' . $sPath, $sUserPiblicId);
                if (!empty($sPath) && ($oNode instanceof SharedFile || $oNode instanceof SharedDirectory)) {
                    $aItems[$sPath] = $oNode->getAccess();
                }
                array_pop($aPaths);
                $sPath = implode('/', $aPaths);
            } while (count($aPaths) > 0);
            $mResult = $aItems;
        }
    }
}
