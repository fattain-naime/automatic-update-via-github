<?php
/**
 * Updater Application via GitHub Releases
 *
 * This script checks GitHub for the latest release of your repository, displays
 * version information and changelog, creates a ZIP backup of your application,
 * downloads the release asset, extracts it, and replaces your existing files.
 * It then updates a local version file (JSON) to reflect the new version.
 *
 *
 * Author: Fattain Naime
 * GitHub: https://github.com/fattain-naime/automatic-update-via-github
 * License: GPLv3 or later
 * Version: 1.0.0
 */

declare(strict_types=1);

// ----------------------------------------------------------------------------
// Configuration
// ----------------------------------------------------------------------------

// Your GitHub repo in "username/repo" format.
const GITHUB_REPO = 'username/repo'; // <-- CHANGE THIS TO YOUR REPO

// Path to version.json (or replace with .txt if preferred).
const CURRENT_VERSION_JSON = __DIR__ . '/version.json';

// Backup directory (should be writable).
const BACKUP_DIR = __DIR__ . '/backups';

// GitHub token for higher API limits and private assets (optional but recommended in production).
// Set this constant to your token string to enable authenticated requests.
// Example: const GITHUB_TOKEN = 'ghp_XXXXXXXXXXXXXXXXXXXXXXXXXXXX';
const GITHUB_TOKEN = '';

// Access control: require a logged-in user by default. Set ADMIN to true to further restrict.
const ACCESS_REQUIRE_LOGIN = false; // Set to true to require login
const ACCESS_REQUIRE_ADMIN = false; // Set to true to require admin role

// Where to redirect unauthenticated/unauthorized users (relative or absolute URL)
const HOME_URL = '..';

// ----------------------------------------------------------------------------
// Environment setup
// ----------------------------------------------------------------------------
error_reporting(E_ALL);
// Production: do not display errors to clients; log them instead
ini_set('display_errors', '0');  // Change to '1' for debugging
ini_set('log_errors', '1'); // Ensure errors are logged
if (!ini_get('error_log')) {
    @ini_set('error_log', __DIR__ . '/update.log'); 
}
set_time_limit(300);
date_default_timezone_set('UTC');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$updateMessage = $_SESSION['update_message'] ?? null;
unset($_SESSION['update_message']);

// ----------------------------------------------------------------------------
// Access control guard
// ----------------------------------------------------------------------------
if (ACCESS_REQUIRE_LOGIN) {
    $isLoggedIn = !empty($_SESSION['user_id'])
        || !empty($_SESSION['logged_in'])
        || !empty($_SESSION['is_admin'])
        || (!empty($_SESSION['user']) && is_array($_SESSION['user']));
    $role = $_SESSION['role'] ?? ($_SESSION['user']['role'] ?? null);
    $isAdmin = (!empty($_SESSION['is_admin']) && $_SESSION['is_admin'] === true)
        || (is_string($role) && in_array(strtolower($role), ['admin','administrator'], true));
    if (!$isLoggedIn || (ACCESS_REQUIRE_ADMIN && !$isAdmin)) {
        header('Cache-Control: no-store');
        // Redirect unauthenticated/unauthorized users to home
        $home = defined('HOME_URL') ? HOME_URL : '..';
        header('Location: ' . $home);
        exit;
    }
}

// ----------------------------------------------------------------------------
// Helper functions
// ----------------------------------------------------------------------------

/**
 * Safe starts_with (PHP 7 compatibility).
 */
function str_starts_with_safe(string $haystack, string $needle): bool {
    if ($needle === '') return true;
    return strncmp($haystack, $needle, strlen($needle)) === 0;
}

/**
 * Call GitHub API (authenticated if GITHUB_TOKEN var is set).
 */
function gh_get(string $url): ?array {
    $ch = curl_init();
    $headers = [
        'User-Agent: PHP-GitHub-Updater/3.1',
        'Accept: application/vnd.github+json'
    ];
    $token = GITHUB_TOKEN;
    if (!empty($token)) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($code !== 200 || $body === false) {
        error_log("GitHub API error $code: $err; URL=$url");
        return null;
    }
    $json = json_decode($body, true);
    return is_array($json) ? $json : null;
}

/**
 * Fetch information about the latest GitHub release.
 */
function fetchLatestRelease(string $repo): ?array {
    return gh_get("https://api.github.com/repos/{$repo}/releases/latest");
}

/**
 * Pick the best ZIP asset from a release (fall back to source zipball).
 * Returns ['url' => ..., 'name' => ..., 'size' => int] or null.
 */
function selectReleaseZip(array $release): ?array {
    if (!empty($release['assets']) && is_array($release['assets'])) {
        foreach ($release['assets'] as $asset) {
            $name = strtolower($asset['name'] ?? '');
            $ct   = strtolower($asset['content_type'] ?? '');
            $url  = $asset['browser_download_url'] ?? '';
            if ($url && (substr($name, -4) === '.zip' || $ct === 'application/zip' || $ct === 'application/octet-stream')) {
                return [
                    'url'  => $url,
                    'name' => $asset['name'] ?? 'update.zip',
                    'size' => (int)($asset['size'] ?? 0)
                ];
            }
        }
    }
    if (!empty($release['zipball_url'])) {
        return ['url' => $release['zipball_url'], 'name' => 'source.zip', 'size' => 0];
    }
    return null;
}

/**
 * Download a file to disk using cURL (works even if allow_url_fopen is off).
 */
function downloadFile(string $url, string $dest): bool {
    $fp = @fopen($dest, 'w+b');
    if ($fp === false) return false;

    $ch = curl_init();
    $headers = ['User-Agent: PHP-GitHub-Updater/3.1'];
    $token = GITHUB_TOKEN;
    if (!empty($token)) {
        $headers[] = 'Authorization: Bearer ' . $token;
        $headers[] = 'Accept: application/octet-stream';
    }
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_FILE           => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_TIMEOUT        => 300,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $ok = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    fclose($fp);

    if ($ok === false || $code < 200 || $code >= 300) {
        @unlink($dest);
        error_log("Download failed ($code): $err; URL=$url");
        return false;
    }
    return file_exists($dest) && filesize($dest) > 0;
}

/**
 * Create a ZIP backup of the specified source directory.
 */
function createBackup(string $source, string $destination): bool {
    if (!extension_loaded('zip') || !is_dir($source)) {
        return false;
    }

    $backupDir = dirname($destination);
    if (!is_dir($backupDir) && !mkdir($backupDir, 0755, true)) {
        return false;
    }
    if (!is_writable($backupDir)) {
        return false;
    }

    $zip = new ZipArchive();
    if ($zip->open($destination, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return false;
    }

    $sourcePath = realpath($source) ?: $source;
    $sourceSep  = rtrim($sourcePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $excludeBackups = rtrim(realpath(BACKUP_DIR) ?: BACKUP_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $thisScript     = realpath(__FILE__);

    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($sourcePath, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $file) {
        $path = $file->getRealPath();
        if ($path === false) { continue; }
        // Skip the backups folder and this script
        if ($excludeBackups && str_starts_with_safe($path, $excludeBackups)) {
            continue;
        }
        if ($path === realpath($destination) || $path === $thisScript) {
            continue;
        }
        $relative = substr($path, strlen($sourceSep));
        if ($file->isDir()) {
            $zip->addEmptyDir($relative);
        } elseif ($file->isFile()) {
            $zip->addFile($path, $relative);
        }
    }
    return $zip->close();
}

/**
 * Recursively remove a directory.
 */
function rrmdir(string $dir): void {
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        if ($f->isDir()) { @rmdir($f->getPathname()); }
        else { @unlink($f->getPathname()); }
    }
    @rmdir($dir);
}

/**
 * Validate that a provided update URL points to an allowed GitHub host.
 */
function isAllowedUpdateUrl(string $url): bool {
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if ($host === '') return false;
    $allowed = [
        'github.com',
        'api.github.com',
        'codeload.github.com',
        'objects.githubusercontent.com'
    ];
    foreach ($allowed as $a) {
        if ($host === $a || substr($host, -strlen('.' . $a)) === '.' . $a) {
            return true;
        }
    }
    return false;
}

/**
 * Copy a file, creating parent dirs; set reasonable permissions.
 */
function copyFileEnsuringDirs(string $src, string $dst): bool {
    $dir = dirname($dst);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return false;
    if (!@copy($src, $dst)) return false;
    @chmod($dst, 0644);
    return true;
}

/**
 * Convert Markdown to basic HTML for the changelog display.
 */
function convertMarkdownToHtml(string $markdown): string {
    $html = htmlspecialchars($markdown, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = preg_replace('/^###\s(.+)$/m', '<h3>$1</h3>', $html);
    $html = preg_replace('/^##\s(.+)$/m',  '<h2>$1</h2>', $html);
    $html = preg_replace('/^#\s(.+)$/m',   '<h1>$1</h1>', $html);
    $html = preg_replace('/(?:\*\*|__)(.*?)(?:\*\*|__)/s', '<strong>$1</strong>', $html);
    $html = preg_replace('/(?:\*|_)(.*?)(?:\*|_)/s', '<em>$1</em>', $html);
    $html = preg_replace('/^- (.+)$/m', '<li>$1</li>', $html);
    if (strpos($html, '<li>') !== false) {
        $html = '<ul>' . $html . '</ul>';
        $html = str_replace('</ul><li>', '<li>', $html);
    }
    return nl2br($html);
}

/**
 * Perform the update: backup, download, extract, replace files, and update version.
 */
function performUpdate(string $zipUrl, string $newVersion): void {
    $messages = [];
    $appRoot  = realpath(__DIR__);
    if (!$appRoot || !is_writable($appRoot)) {
        $_SESSION['update_message'] = ['error', '<b>Update Failed!</b> Application directory is not writable.'];
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    // Step 1: Create a backup
    $backupFile = 'backup_' . date('Y-m-d_H-i-s') . '.zip';
    $backupPath = BACKUP_DIR . '/' . $backupFile;
    $messages[] = 'Step 1/6: Creating backup…';
    if (!createBackup($appRoot, $backupPath)) {
        $_SESSION['update_message'] = ['error', '<b>Update Failed!</b> Could not create backup.'];
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }
    $messages[] = "Backup created: {$backupFile}";

    // Step 2: Download
    $messages[] = 'Step 2/6: Downloading new version…';
    $downloadFile = $appRoot . '/update_' . time() . '.zip';
    if (!downloadFile($zipUrl, $downloadFile)) {
        $_SESSION['update_message'] = ['error', '<b>Update Failed!</b> Download failed.'];
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }
    $messages[] = 'Download complete.';

    // Step 3: Extract
    $messages[] = 'Step 3/6: Extracting files…';
    $zip = new ZipArchive();
    if ($zip->open($downloadFile) !== true) {
        @unlink($downloadFile);
        $_SESSION['update_message'] = ['error', '<b>Update Failed!</b> Could not open downloaded ZIP.'];
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }
    $tempDir = $appRoot . '/temp_update_' . time();
    if (!@mkdir($tempDir, 0755, true)) {
        $zip->close();
        $_SESSION['update_message'] = ['error', '<b>Update Failed!</b> Could not create temp directory.'];
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }
    if (!$zip->extractTo($tempDir)) {
        $zip->close();
        rrmdir($tempDir);
        $_SESSION['update_message'] = ['error', '<b>Update Failed!</b> ZIP extraction failed.'];
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }
    $firstEntry = $zip->getNameIndex(0) ?: '';
    $zip->close();

    // Descend into top-level folder if present
    $sourceDir = $tempDir;
    if ($firstEntry && strpos($firstEntry, '/') !== false) {
        $topFolder = substr($firstEntry, 0, strpos($firstEntry, '/'));
        $children  = array_values(array_diff(scandir($tempDir) ?: [], ['.', '..']));
        if (count($children) === 1 && is_dir($tempDir . '/' . $topFolder)) {
            $sourceDir = $tempDir . '/' . $topFolder;
        }
    }

    // Step 4: Copy over (skip updater & backups)
    $messages[] = 'Step 4/6: Replacing files…';
    $thisScript = realpath(__FILE__);
    $excludeBackups = realpath(BACKUP_DIR) ?: BACKUP_DIR;

    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($sourceDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    $errors = [];
    foreach ($it as $item) {
        $rel     = $it->getSubPathName();
        $srcPath = $item->getPathname();
        $dstPath = $appRoot . DIRECTORY_SEPARATOR . $rel;

        // Skip the backups dir and this updater script (by path)
        $dstRealParent = realpath(dirname($dstPath)) ?: dirname($dstPath);
        if ($excludeBackups && str_starts_with_safe($dstRealParent, $excludeBackups)) {
            continue;
        }
        if ($thisScript && realpath($dstPath) === $thisScript) {
            continue; // don't overwrite the running updater
        }

        if ($item->isDir()) {
            if (!is_dir($dstPath) && !@mkdir($dstPath, 0755, true) && !is_dir($dstPath)) {
                $errors[] = "Failed to create dir: $rel";
            }
        } else {
            if (!copyFileEnsuringDirs($srcPath, $dstPath)) {
                $errors[] = "Failed to copy: $rel";
            }
        }
    }
    if ($errors) {
        $_SESSION['update_message'] = ['error', '<b>Update Failed!</b> Could not replace some files.', $errors];
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    // Step 5: Cleanup
    $messages[] = 'Step 5/6: Cleaning up…';
    @unlink($downloadFile);
    rrmdir($tempDir);

    // Step 6: Update version + reset opcache
    $messages[] = 'Step 6/6: Finalizing update…';
    @file_put_contents(CURRENT_VERSION_JSON, json_encode(['version' => $newVersion], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    if (function_exists('opcache_reset')) { @opcache_reset(); }
    $messages[] = "Version updated to {$newVersion}.";

    $_SESSION['update_message'] = ['success', '<b>Update Successful!</b> Your application is now up to date.', $messages];
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

// ----------------------------------------------------------------------------
// Handle update request (POST)
// ----------------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $zipUrl     = filter_input(INPUT_POST, 'zip_url', FILTER_VALIDATE_URL);
    $newVersion = trim($_POST['new_version'] ?? '');
    if ($zipUrl && $newVersion !== '') {
        performUpdate($zipUrl, $newVersion);
    } else {
        $_SESSION['update_message'] = ['error', '<b>Update Failed!</b> Invalid update data received.'];
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }
}

// ----------------------------------------------------------------------------
// Read current and latest version info
// ----------------------------------------------------------------------------
$currentInfo  = is_file(CURRENT_VERSION_JSON)
    ? json_decode(file_get_contents(CURRENT_VERSION_JSON), true)
    : ['version' => 'Not Found'];
$currentVersion = (string)($currentInfo['version'] ?? 'Not Found');

$latestRelease   = fetchLatestRelease(GITHUB_REPO);
$latestVersion   = $latestRelease['tag_name'] ?? 'Error';
$asset           = $latestRelease ? selectReleaseZip($latestRelease) : null;
$zipUrl          = $asset['url'] ?? '';
$changelog       = $latestRelease['body'] ?? '';
// Use semantic version comparison where possible; strip leading 'v' or 'V'
$normalizeVer = function(string $v): string {
    $v = trim($v);
    if ($v !== '' && ($v[0] === 'v' || $v[0] === 'V')) { $v = substr($v, 1); }
    return $v;
};
$currentNorm = $normalizeVer($currentVersion);
$latestNorm  = $normalizeVer((string)$latestVersion);
$updateAvailable = ($latestRelease !== null
    && $currentNorm !== '' && $latestNorm !== ''
    && version_compare($currentNorm, $latestNorm, '<'));

// Human‑friendly date
$publishedAt   = $latestRelease['published_at'] ?? '';
$publishedHuman = '';
if ($publishedAt) {
    $ts = strtotime($publishedAt);
    if ($ts) {
        $publishedHuman = date('M j, Y', $ts);
    }
}
$changelogHtml = convertMarkdownToHtml($changelog);

// ----------------------------------------------------------------------------
// Output the UI
// ----------------------------------------------------------------------------
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Application Update</title>
  <style>
    * { margin:0; padding:0; box-sizing:border-box; }
    body { font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Oxygen,Ubuntu,Cantarell,sans-serif; background:linear-gradient(135deg,#667eea 0%,#764ba2 100%); min-height:100vh; display:flex; align-items:center; justify-content:center; padding:20px; }
    .update-container { background:#fff; border-radius:16px; box-shadow:0 20px 40px rgba(0,0,0,.1); max-width:560px; width:100%; overflow:hidden; position:relative; }
    .update-header { background:#f8fafc; padding:32px 32px 24px; text-align:center; border-bottom:1px solid #e2e8f0; }
    .update-icon { width:64px; height:64px; background:#3b82f6; border-radius:16px; margin:0 auto 16px; display:flex; align-items:center; justify-content:center; color:#fff; font-size:28px; }
    .update-title { font-size:24px; font-weight:600; color:#1e293b; margin-bottom:8px; }
    .update-subtitle { color:#64748b; font-size:14px; }
    .update-content { padding:32px; }
    .version-info { display:grid; grid-template-columns:1fr 1fr; gap:24px; margin-bottom:32px; }
    .version-card { text-align:center; padding:20px; background:#f8fafc; border-radius:12px; border:1px solid #e2e8f0; }
    .version-label { font-size:12px; font-weight:500; color:#64748b; text-transform:uppercase; letter-spacing:.5px; margin-bottom:8px; }
    .version-number { font-size:20px; font-weight:700; color:#1e293b; }
    .update-details { margin-bottom:32px; }
    .detail-row { display:flex; justify-content:space-between; align-items:center; padding:12px 0; border-bottom:1px solid #f1f5f9; }
    .detail-row:last-child{ border-bottom:none; }
    .detail-label{ font-size:14px; color:#64748b; font-weight:500; }
    .detail-value{ font-size:14px; color:#1e293b; font-weight:600; }
    .changelog{ margin-bottom:32px; }
    .changelog-title{ font-size:16px; font-weight:600; color:#1e293b; margin-bottom:16px; }
    .changelog-content{ background:#f8fafc; border-radius:8px; padding:16px; border:1px solid #e2e8f0; max-height:160px; overflow-y:auto; white-space:pre-wrap; }
    .update-button{ width:100%; padding:16px; background:#3b82f6; color:#fff; border:none; border-radius:12px; font-size:16px; font-weight:600; cursor:pointer; transition:all .2s ease; position:relative; overflow:hidden; }
    .update-button:hover:not(:disabled){ background:#2563eb; transform:translateY(-1px); box-shadow:0 8px 16px rgba(59,130,246,.3); }
    .update-button:disabled{ background:#94a3b8; cursor:not-allowed; transform:none; box-shadow:none; }
    .update-button.success{ background:#10b981; }
    .update-button.success:hover{ background:#059669; }
    .progress-container{ display:none; margin-top:24px; }
    .progress-bar{ width:100%; height:8px; background:#e2e8f0; border-radius:4px; overflow:hidden; margin-bottom:16px; }
    .progress-fill{ height:100%; background:#3b82f6; border-radius:4px; transition:width .3s ease; width:0%; }
    .progress-text{ text-align:center; font-size:14px; color:#64748b; font-weight:500; }
    .success-message{ display:none; text-align:center; padding:24px 32px; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:12px; margin:32px; margin-bottom:0; }
    .success-icon{ width:48px; height:48px; background:#10b981; border-radius:50%; margin:0 auto 16px; display:flex; align-items:center; justify-content:center; color:#fff; font-size:24px; }
    .success-title{ font-size:18px; font-weight:600; color:#065f46; margin-bottom:8px; }
    .success-subtitle{ font-size:14px; color:#047857; }
    .main-content{ transition:opacity .3s ease; }
    .main-content.hidden{ display:none; }
    .home-button-container{ display:none; padding:32px; padding-top:24px; }
    .prerelease-warning { padding:16px; background:#fffbe8; border:1px solid #fde68a; border-radius:12px; margin-bottom:24px; }
    .prerelease-warning h4 { color:#a16207; font-size:14px; font-weight:600; margin-bottom:8px; }
    .prerelease-warning p { color:#a16207; font-size:13px; line-height:1.5; }
    .button-group { display: flex; gap: 16px; }
    .cancel-button { width: 100%; padding: 16px; background: #e2e8f0; color: #1e293b; border: none; border-radius: 12px; font-size: 16px; font-weight: 600; cursor: pointer; transition: all .2s ease; }
    .cancel-button:hover { background: #cbd5e1; }
    @media (max-width:640px){
      .update-container{ margin:10px; border-radius:12px; }
      .update-header{ padding:24px 24px 20px; }
      .update-content{ padding:24px; }
      .version-info{ grid-template-columns:1fr; gap:16px; margin-bottom:24px; }
      .update-title{ font-size:20px; }
      .version-number{ font-size:18px; }
      .success-message{ margin:24px; margin-bottom:0; padding:20px 24px; }
      .home-button-container{ padding:24px; padding-top:20px; }
      .button-group { flex-direction: column; }
    }
    @media (max-width:480px){
      body{ padding:10px; }
      .update-header{ padding:20px 20px 16px; }
      .update-content{ padding:20px; }
      .update-icon{ width:56px; height:56px; font-size:24px; }
      .success-message{ margin:20px; margin-bottom:0; padding:16px 20px; }
      .home-button-container{ padding:20px; padding-top:16px; }
    }
    .flash{ padding:16px; margin:16px 24px 0; border-radius:10px; border-left:6px solid; display:none; }
    .flash.success{ background:#ecfdf5; color:#065f46; border-color:#10b981; }
    .flash.error{ background:#fef2f2; color:#991b1b; border-color:#ef4444; }
    .flash ul{ margin-top:8px; padding-left:18px; }
  </style>
</head>
<body>
  <div class="update-container">
    <?php if ($updateMessage): ?>
      <div class="flash <?php echo htmlspecialchars($updateMessage[0]); ?>" style="display:block;">
        <div><strong><?php echo strip_tags($updateMessage[1], '<b><strong>'); ?></strong></div>
        <?php if (isset($updateMessage[2]) && is_array($updateMessage[2])): ?>
          <ul>
            <?php foreach ($updateMessage[2] as $log): ?>
              <li><?php echo htmlspecialchars($log); ?></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <div class="success-message" id="successMessage">
      <div class="success-icon">✓</div>
      <h3 class="success-title">Update Completed Successfully!</h3>
      <p class="success-subtitle">Your application has been updated to version <span id="successVersion"><?php echo htmlspecialchars($latestVersion); ?></span></p>
    </div>

    <div class="main-content" id="mainContent">
      <div class="update-header">
        <div class="update-icon">⬆</div>
        <h1 class="update-title">Application Update</h1>
        <p class="update-subtitle">
          <?php if ($updateAvailable): ?>A new version is available
          <?php elseif ($latestVersion === 'Error'): ?>Could not load latest version information
          <?php else: ?>You're up to date!
          <?php endif; ?>
        </p>
      </div>

      <div class="update-content">
        <div class="version-info">
          <div class="version-card">
            <div class="version-label">Current Version</div>
            <div class="version-number"><?php echo htmlspecialchars($currentVersion); ?></div>
          </div>
          <div class="version-card">
            <div class="version-label">New Version</div>
            <div class="version-number"><?php echo htmlspecialchars($latestVersion); ?></div>
          </div>
        </div>

        <div class="update-details">
          <?php if ($publishedHuman): ?>
          <div class="detail-row">
            <span class="detail-label">Release Date</span>
            <span class="detail-value"><?php echo htmlspecialchars($publishedHuman); ?></span>
          </div>
          <?php endif; ?>
          <div class="detail-row">
            <span class="detail-label">Release Type</span>
            <span class="detail-value"><?php echo ($latestRelease['prerelease'] ?? false) ? 'Pre-release' : 'Stable'; ?></span>
          </div>
          <?php if (!empty($asset['size'])): ?>
          <div class="detail-row">
            <span class="detail-label">File Size</span>
            <span class="detail-value"><?php echo htmlspecialchars(number_format(($asset['size']) / 1024 / 1024, 2) . ' MB'); ?></span>
          </div>
          <?php endif; ?>
          <div class="detail-row">
            <span class="detail-label">Estimated Time</span>
            <span class="detail-value">3–5 minutes</span>
          </div>
        </div>

        <?php if ($changelogHtml): ?>
        <div class="changelog">
          <h3 class="changelog-title">What's New</h3>
          <div class="changelog-content"><?php echo $changelogHtml; ?></div>
        </div>
        <?php endif; ?>

        <?php if ($updateAvailable && $zipUrl): ?>
          <?php if ($latestRelease['prerelease'] ?? false): ?>
            <div class="prerelease-warning">
              <h4>⚠️ Caution: Pre‑release Version</h4>
              <p>This version is marked as pre-release. Proceed only if you are comfortable testing beta software.</p>
            </div>
          <?php endif; ?>
        <form method="POST" action="" onsubmit="return startUpdate(event)">
          <input type="hidden" name="update" value="1">
          <input type="hidden" name="zip_url" value="<?php echo htmlspecialchars($zipUrl); ?>">
          <input type="hidden" name="new_version" value="<?php echo htmlspecialchars($latestVersion); ?>">
          <div class="button-group">
            <?php if ($latestRelease['prerelease'] ?? false): ?>
              <button type="button" class="cancel-button" onclick="goToHome()">Cancel</button>
            <?php endif; ?>
            <button type="submit" class="update-button" id="updateBtn"><span id="buttonText">Update Now</span></button>
          </div>
        </form>
        <?php elseif ($latestVersion === 'Error'): ?>
          <button class="update-button" disabled>Unable to check for updates</button>
        <?php else: ?>
          <button class="update-button success" disabled>Up to date</button>
        <?php endif; ?>

        <div class="progress-container" id="progressContainer">
          <div class="progress-bar"><div class="progress-fill" id="progressFill"></div></div>
          <div class="progress-text" id="progressText">Preparing update…</div>
        </div>
      </div>
    </div>

    <div class="home-button-container" id="homeButtonContainer">
      <button class="update-button success" onclick="goToHome()">Go to Home</button>
    </div>
  </div>

  <script>
    // Client‑side progress simulation for visual feedback (no actual update work done in JS)
    const updateSteps = [
      { text: 'Step 1/6: Creating backup…',    progress: 16 },
      { text: 'Step 2/6: Downloading new version…', progress: 33 },
      { text: 'Step 3/6: Extracting files…',    progress: 50 },
      { text: 'Step 4/6: Replacing files…',     progress: 75 },
      { text: 'Step 5/6: Cleaning up…',         progress: 90 },
      { text: 'Step 6/6: Finalizing update…',   progress: 100 }
    ];
    let currentStep = 0;

    function startUpdate(e) {
      const btn = document.getElementById('updateBtn');
      const prog = document.getElementById('progressContainer');
      const txt = document.getElementById('buttonText');
      btn.disabled = true;
      txt.textContent = 'Updating…';
      prog.style.display = 'block';
      simulateProgress();
      return true; // allow form submission
    }
    function simulateProgress() {
      if (currentStep < updateSteps.length) {
        const step = updateSteps[currentStep];
        updateProgress(step.progress, step.text);
        currentStep++;
        setTimeout(simulateProgress, 1000);
      }
    }
    function updateProgress(progress, text) {
      document.getElementById('progressFill').style.width = progress + '%';
      document.getElementById('progressText').textContent = text;
    }
    function goToHome() {
      window.location.href = '..';
    }
    <?php if ($updateMessage && $updateMessage[0] === 'success'): ?>
      (function() {
        document.getElementById('mainContent').classList.add('hidden');
        document.getElementById('successMessage').style.display = 'block';
        document.getElementById('homeButtonContainer').style.display = 'block';
        document.getElementById('successVersion').textContent = <?php echo json_encode($latestVersion); ?>;
      })();
    <?php endif; ?>
  </script>
</body>
</html>
