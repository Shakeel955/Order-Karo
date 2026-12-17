<?php
declare(strict_types=1);

/**
 * Secret and safety scan (Phase 9, free, no tools needed): looks through every file git tracks for things that must
 * never be committed. Exit code 1 if anything is found, so CI can block it.   php scripts/secret-scan.php
 */
$root = dirname(__DIR__);
chdir($root);
$files = array_filter(explode("\n", (string) shell_exec('git ls-files 2>&1')));
if ($files === [] || str_starts_with($files[0], 'fatal')) {
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) { $files[] = str_replace($root . DIRECTORY_SEPARATOR, '', $f->getPathname()); }
}
$patterns = [
    'private key block' => '/-----BEGIN (?:RSA |EC |OPENSSH |DSA )?PRIVATE KEY-----/',
    'live payment key' => '/\b(?:sk|rk)_live_[A-Za-z0-9]{16,}/',
    'Brevo API key' => '/\bxkeysib-[A-Za-z0-9]{20,}/',
    'Google OAuth secret' => '/\bGOCSPX-[A-Za-z0-9_-]{20,}/',
    'Supabase service key (JWT)' => '/\beyJ[A-Za-z0-9_-]{20,}\.eyJ[A-Za-z0-9_-]{20,}\.[A-Za-z0-9_-]{20,}/',
    'AWS access key' => '/\bAKIA[0-9A-Z]{16}\b/',
    'GitHub token' => '/\bgh[pousr]_[A-Za-z0-9]{30,}/',
    'password in a URL' => '#://[^/\s:@]+:[^/\s:@]{6,}@[a-z0-9.-]+#i',
];
$skip = '#^(docs/design/|public/assets/(fonts|img|brand)/|storage/|tests/|\.git/)#';
$found = 0;
foreach ($files as $file) {
    if ($file === '' || preg_match($skip, $file) || !is_file($file) || filesize($file) > 2_000_000) { continue; }
    if (preg_match('/\.(png|jpg|jpeg|gif|woff2?|ico|zip|gz|pdf|fig)$/i', $file)) { continue; }
    $text = (string) file_get_contents($file);
    foreach ($patterns as $label => $regex) {
        if (preg_match($regex, $text, $m)) {
            $found++;
            echo "FOUND $label in $file\n";
        }
    }
}
foreach (['.env', '.env.local', 'credentials.txt'] as $forbidden) {
    if (in_array($forbidden, $files, true)) { $found++; echo "FOUND tracked secret file $forbidden\n"; }
}
echo $found === 0 ? 'Secret scan: clean (' . count($files) . " files checked).\n" : "Secret scan: $found problem(s).\n";
exit($found === 0 ? 0 : 1);
