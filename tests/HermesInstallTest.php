<?php
/**
 * lib/HermesInstall.php: vanilla Hermes as a git checkout at pikkumies/hermes, bootstrapped the way upstream's
 * installers do (pinned uv, bootstrap Python, pm.cli install) and updated on its own path (ADR-0033).
 * Hermetic: a local bare repository stands in for GitHub (file://), a fake uv (in a tarball pinned by
 * sha256 in the fixture's pm/lock.json, fetched by curl from file://), a fake bootstrap Python whose
 * `-m pm.cli install` writes .hermes/bin/hermes, and HermesInstall::$root points at a temp pikkumies/.
 * Never the network, never the real pikkumies/hermes.
 */

/** Write an executable PHP script (fake binary) to $path. */
function hermesTFake($path, $body)
{
    file_put_contents($path, '#!' . PHP_BINARY . "\n<?php\n" . $body);
    chmod($path, 0755);
}

/** Run a command line, throw when it fails; returns trimmed stdout. */
function hermesTSh($cmd)
{
    $out = [];
    exec($cmd . ' 2>&1', $out, $code);
    if ($code !== 0) {
        throw new Exception("command failed ($code): $cmd: " . implode("\n", $out));
    }
    return trim(implode("\n", $out));
}

/**
 * A temp world: remote.git (tags v0.9.0, v2026.9.24, v0.10.0, then an unreleased main commit) whose tree
 * holds every CONFIG_FACTS text, tests/ website/ apps/, an upstream-style .gitignore, a setup-hermes.sh
 * that must never run, and pm/lock.json pinning the fake uv tarball by sha256 ($badSha pins a wrong one).
 * Also a fake bin dir, a log every fake appends to, a HOME, and pikkumies/ as the root.
 */
function hermesTWorld($badSha = false)
{
    if (trim((string) shell_exec('command -v git 2>/dev/null')) === '' || trim((string) shell_exec('command -v curl 2>/dev/null')) === '') {
        skip('git or curl is not installed here');
    }
    $t = testTempDir('pk-hermes');
    $bin = "$t/fakebin";
    mkdir($bin);
    mkdir("$t/home");
    $log = "$t/fake.log";
    $logLine = 'file_put_contents(getenv("PK_FAKE_LOG"), %s . "\n", FILE_APPEND);';
    // Fake hermes: logs its argv; `hooks test` prints what the real one prints for a block, or the text in PK_FAKE_HOOK_OUT.
    hermesTFake("$bin/fake-hermes", sprintf($logLine, '"hermes " . implode(" ", array_slice($argv, 1))') . '
if (isset($argv[2]) && $argv[1] === "hooks" && $argv[2] === "test") {
    $i = array_search("--payload-file", $argv, true);
    file_put_contents(getenv("PK_FAKE_LOG"), "payload " . ($i !== false ? file_get_contents($argv[$i + 1]) : "none") . "\n", FILE_APPEND);
    $o = getenv("PK_FAKE_HOOK_OUT");
    // PK_FAKE_REQUIRE_MANAGED: like the real one, no Pikkumies hooks without the managed layer in the environment.
    if (getenv("PK_FAKE_REQUIRE_MANAGED") && (string) getenv("HERMES_MANAGED_DIR") === "") { $o = "      parsed: <none>\n"; }
    // PK_FAKE_HOOKLOG_DIR + PK_FAKE_HOOKLOG_ROW (unit:outcome): the hook log row the orchestrator writes during the test.
    if ((string) getenv("PK_FAKE_HOOKLOG_DIR") !== "") {
        list($u, $oc) = explode(":", (string) getenv("PK_FAKE_HOOKLOG_ROW"), 2);
        @mkdir(getenv("PK_FAKE_HOOKLOG_DIR"), 0700, true);
        file_put_contents(getenv("PK_FAKE_HOOKLOG_DIR") . "/" . gmdate("Ymd") . ".jsonl", json_encode(["ts" => gmdate("Y-m-d\\TH:i:s\\Z"), "event" => "pre_tool_call", "unit" => $u, "ms" => 1, "outcome" => $oc]) . "\n", FILE_APPEND);
    }
    echo $o !== false && $o !== "" ? $o : "      parsed (Hermes wire shape): {\"action\": \"block\", \"message\": \"Pikkumies safety: filesystem format. Refused outright, not asked.\"}\n";
}
// `config set` of a pinned key: what Hermes prints when it refuses one, or the text in PK_FAKE_SET_OUT (exit 0).
if (isset($argv[2]) && $argv[1] === "config" && $argv[2] === "set") {
    $o = getenv("PK_FAKE_SET_OUT");
    if ($o !== false && $o !== "") { echo $o; exit(0); }
    fwrite(STDERR, "Cannot set " . $argv[3] . ": it is managed by your administrator (" . getenv("HERMES_MANAGED_DIR") . "/config.yaml) and cannot be changed.\n");
    exit(1);
}
');
    // Fake bootstrap Python: only `-m pm.cli install ...`, which publishes the tree's launcher like pm does.
    hermesTFake("$bin/boot-python", sprintf($logLine, '"pm " . implode(" ", array_slice($argv, 1)) . " | cwd=" . getcwd() . " | HERMES_HOME=" . getenv("HERMES_HOME") . " | RUNTIME_DIR=" . var_export(getenv("HERMES_RUNTIME_DIR"), true)') . '
$always = (string) getenv("PK_FAKE_PM_FAIL_ALWAYS");
if ($always !== "" && strpos(implode(" ", $argv), $always) !== false) {
    exit(1);
}
$once = (string) getenv("PK_FAKE_PM_FAIL_ONCE");
$match = (string) getenv("PK_FAKE_PM_FAIL_MATCH");
if ($once !== "" && !file_exists($once) && ($match === "" || strpos(implode(" ", $argv), $match) !== false)) {
    touch($once);
    exit(1);
}
if (array_slice($argv, 1, 3) !== ["-m", "pm.cli", "install"]) { exit(2); }
@mkdir(getcwd() . "/.hermes/bin", 0700, true);
copy(' . var_export("$bin/fake-hermes", true) . ', getcwd() . "/.hermes/bin/hermes");
chmod(getcwd() . "/.hermes/bin/hermes", 0755);
');
    // Fake uv: python install puts the bootstrap Python under UV_PYTHON_INSTALL_DIR; python find prints it.
    mkdir("$t/uvsrc/uv-x86_64-unknown-linux-gnu", 0700, true);
    hermesTFake("$t/uvsrc/uv-x86_64-unknown-linux-gnu/uv", sprintf($logLine, '"uv " . implode(" ", array_slice($argv, 1)) . " | PYDIR=" . getenv("UV_PYTHON_INSTALL_DIR") . " | CACHE=" . getenv("UV_CACHE_DIR") . " | NOCONFIG=" . getenv("UV_NO_CONFIG")') . '
$py = getenv("UV_PYTHON_INSTALL_DIR") . "/cpython-" . end($argv) . "/bin/python3";
if (array_slice($argv, 1, 2) === ["python", "install"]) { @mkdir(dirname($py), 0700, true); copy(' . var_export("$bin/boot-python", true) . ', $py); chmod($py, 0755); exit(0); }
if (array_slice($argv, 1, 2) === ["python", "find"]) { if (!is_readable(getcwd())) { fwrite(STDERR, "error: failed to query metadata of symlink .venv: Permission denied\n"); exit(2); } if (getenv("PK_FAKE_FIND_FAIL")) { fwrite(STDERR, "error: fake find failure\n"); exit(2); } if (!is_file($py)) { exit(2); } echo $py, "\n"; exit(0); }
exit(0);
');
    hermesTSh('tar -czf ' . escapeshellarg("$t/uv.tar.gz") . ' -C ' . escapeshellarg("$t/uvsrc") . ' uv-x86_64-unknown-linux-gnu');
    $sha = $badSha ? str_repeat('0', 64) : hash_file('sha256', "$t/uv.tar.gz");

    $w = "$t/work";
    mkdir("$w/pm", 0700, true);
    foreach (array_merge(HermesInstall::CONFIG_FACTS, HermesInstall::LAYER_FACTS) as $fact) {
        @mkdir(dirname("$w/{$fact[0]}"), 0700, true);
        file_put_contents("$w/{$fact[0]}", (is_file("$w/{$fact[0]}") ? file_get_contents("$w/{$fact[0]}") : '') . $fact[1] . "\n");
    }
    foreach (['tests', 'website', 'apps'] as $d) {
        mkdir("$w/$d");
        file_put_contents("$w/$d/keep.txt", "upstream $d\n");
    }
    $art = ['url' => 'file://' . "$t/uv.tar.gz", 'sha256' => $sha];
    file_put_contents("$w/pm/lock.json", json_encode(['schema' => 1, 'packages' => [
        'python' => ['version' => '3.14.7+20260901', 'artifacts' => []],
        'uv' => ['version' => '0.0.1', 'artifacts' => ['linux-x64' => $art, 'linux-arm64' => $art, 'darwin-x64' => $art, 'darwin-arm64' => $art]],
    ]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    file_put_contents("$w/pm/artifact-mirror.json", "{\n  \"origin\": \"file://$t/mirror\",\n  \"prefix\": \"sha256/\"\n}\n");
    hermesTFake("$w/setup-hermes.sh", sprintf($logLine, '"SETUP SCRIPT RAN"'));
    file_put_contents("$w/.gitignore", ".hermes/\ninstall-stamp.json\n");
    $g = 'git -C ' . escapeshellarg($w) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false -c tag.gpgsign=false ';
    hermesTSh('git init -q ' . escapeshellarg($w));
    hermesTSh($g . 'add -A');
    hermesTSh($g . 'commit -q -m one');
    hermesTSh($g . 'tag v0.9.0');
    file_put_contents("$w/two.txt", "two\n");
    hermesTSh($g . 'add -A');
    hermesTSh($g . 'commit -q -m two');
    hermesTSh($g . 'tag v2026.9.24');
    hermesTSh($g . 'tag -a v0.10.0 -m release'); // annotated: ls-remote lists a peeled ^{} line too
    $release = hermesTSh($g . 'rev-parse HEAD');
    file_put_contents("$w/three.txt", "unreleased\n");
    hermesTSh($g . 'add -A');
    hermesTSh($g . 'commit -q -m unreleased');
    hermesTSh('git clone -q --bare ' . escapeshellarg($w) . ' ' . escapeshellarg("$t/remote.git"));
    $root = "$t/pikkumies";
    mkdir($root, 0700);
    return ['t' => $t, 'root' => $root, 'repo' => 'file://' . "$t/remote.git", 'bin' => $bin, 'log' => $log, 'release' => $release, 'work' => $w, 'home' => "$t/home"];
}

/** Run $fn with HermesInstall pointed at the world, fakes first on PATH, and the seams reset afterwards. */
function hermesTIn(array $w, callable $fn, array $env = [])
{
    HermesInstall::$root = $w['root'];
    HermesInstall::$repo = $w['repo'];
    try {
        return testWithEnv(array_merge(['PATH' => $w['bin'] . ':' . getenv('PATH'), 'PK_FAKE_LOG' => $w['log'], 'PIKKUMIES_SKIP_HERMES' => null, 'HOME' => $w['home'], 'HERMES_RUNTIME_DIR' => null], $env), $fn);
    } finally {
        HermesInstall::$root = null;
        HermesInstall::$repo = null;
        CronTick::$setprivPresentOverride = null;
        CronTick::$mightEscalateOverride = null;
    }
}

/** Wait (up to 30 s) until the background build wrote the ready marker. */
function hermesTWaitReady(array $w)
{
    for ($i = 0; $i < 300; $i++) {
        clearstatcache();
        if (is_file($w['root'] . '/include/.hermes-ready')) {
            return;
        }
        usleep(100000);
    }
    throw new Exception('build never finished: ' . @file_get_contents($w['root'] . '/local/install.log'));
}

/** A complete install without a build: tree with .git, the marker, the pm launcher. */
function hermesTFakeComplete(array $w)
{
    $tree = $w['root'] . '/hermes';
    mkdir("$tree/.git", 0700, true);
    mkdir("$tree/.hermes/bin", 0700, true);
    copy($w['bin'] . '/fake-hermes', "$tree/.hermes/bin/hermes");
    chmod("$tree/.hermes/bin/hermes", 0755);
    mkdir($w['root'] . '/include', 0700, true);
    touch($w['root'] . '/include/.hermes-ready');
    return $tree;
}

/**
 * A complete install cloned from the world's remote at a new release $tag (committed and tagged in the work tree first): with
 * $drop, that release lacks the browse guard's config text, like Hermes v0.22.6 (ADR-0033 amendment 2026-11-03).
 */
function hermesTCompleteAt(array $w, $tag, $drop)
{
    $g = 'git -C ' . escapeshellarg($w['work']) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false -c tag.gpgsign=false ';
    $fact = HermesInstall::CONFIG_FACTS['browser.restrict_evaluate'];
    $policy = $w['work'] . '/' . $fact[0];
    file_put_contents($policy, $drop ? "# removed upstream\n" : $fact[1] . "\n");
    // Eternals add one key on hosts that enable them (HermesInstall::configFacts); a release that keeps every key keeps it too.
    file_put_contents($w['work'] . '/hermes_cli/config_defaults.py', '"terminal_continue":' . "\n", FILE_APPEND);
    hermesTSh($g . 'add -A');
    hermesTSh($g . 'commit -q -m ' . escapeshellarg($tag));
    hermesTSh($g . 'tag ' . escapeshellarg($tag));
    hermesTSh($g . 'push -q ' . escapeshellarg($w['t'] . '/remote.git') . ' ' . escapeshellarg($tag));
    $tree = $w['root'] . '/hermes';
    hermesTSh('git clone -q --depth 1 --branch ' . escapeshellarg($tag) . ' ' . escapeshellarg($w['repo']) . ' ' . escapeshellarg($tree));
    mkdir("$tree/.hermes/bin", 0700, true);
    copy($w['bin'] . '/fake-hermes', "$tree/.hermes/bin/hermes");
    chmod("$tree/.hermes/bin/hermes", 0755);
    @mkdir($w['root'] . '/include', 0700, true);
    touch($w['root'] . '/include/.hermes-ready');
    // The person's own Hermes data (sessions, memories) lives in HERMES_HOME, which a move aside never touches.
    @mkdir($w['root'] . '/local/hermes/sessions', 0700, true);
    file_put_contents($w['root'] . '/local/hermes/sessions/one.json', "{\"mine\":1}\n");
    return $tree;
}

return [
    'hermes status: prefer an exact stable release even when a canary tag is annotated' => function () {
        $w = hermesTWorld();
        try {
            $tree = hermesTCompleteAt($w, 'v9.0.0', true);
            hermesTSh('git -C ' . escapeshellarg($tree) . ' -c user.name=t -c user.email=t@t -c tag.gpgsign=false tag -a canary.1-v9.0.0 -m canary');
            hermesTIn($w, function () {
                check(HermesInstall::status()['rev'] === 'v9.0.0', 'canary masked a stable tag');
                check(HermesInstall::refusedNewerRelease() === 'v9.0.0', 'recovery lost the stable release');
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes release: the newest stable vX.Y.Z tag, never a date tag, a canary or a peeled line' => function () {
        $sha = str_repeat('a', 40);
        $out = "$sha\trefs/tags/v2026.9.24\n$sha\trefs/tags/v0.21.7\n$sha\trefs/tags/v0.22.1\n$sha\trefs/tags/v0.22.10^{}\n"
            . "$sha\trefs/tags/v0.22.2\n$sha\trefs/tags/v0.22.3+canary.20261016T065950Z\n$sha\trefs/tags/v0.22.9-rc1\n$sha\trefs/tags/0.99.0\n$sha\trefs/heads/main\n";
        check(HermesInstall::latestTag($out) === 'v0.22.2', 'got ' . HermesInstall::latestTag($out));
        check(HermesInstall::latestTag("$sha\trefs/tags/v0.9.0\r\n$sha\trefs/tags/v0.10.0\r\n") === 'v0.10.0', 'version order, not string order');
        check(HermesInstall::latestTag('') === '' && HermesInstall::latestTag("fatal: unable to access\n") === '', 'no tags must give no tag');
        $tag = 'v' . HermesInstall::NEWEST_CHECKED;
        check(HermesInstall::latestTag("$sha\trefs/tags/v0.22.5\n$sha\trefs/tags/$tag\n$sha\trefs/tags/v9.0.0\n") === $tag, 'the checked release must win over older and unchecked tags');
    },
    'hermes bootstrap: the machine target and the uv/python pins are read from pm/lock.json like setup-hermes.sh' => function () {
        check(HermesInstall::target('Linux', 'x86_64') === 'linux-x64' && HermesInstall::target('Linux', 'aarch64') === 'linux-arm64'
            && HermesInstall::target('Darwin', 'arm64') === 'darwin-arm64', 'targets');
        check(HermesInstall::target('FreeBSD', 'x86_64') === '' && HermesInstall::target('Linux', 'i686') === '', 'no build: no target');
        $sha = str_repeat('ab', 32);
        $lock = ['packages' => ['python' => ['version' => '3.14.7+20260901'], 'uv' => ['version' => '0.12.3', 'artifacts' => [
            'linux-x64' => ['url' => 'https://github.com/astral-sh/uv/releases/download/0.12.3/uv-x86_64-unknown-linux-gnu.tar.gz', 'sha256' => $sha],
            'linux-arm64' => ['url' => 'http://example.invalid/uv.tar.gz', 'sha256' => $sha],
            'darwin-x64' => ['url' => 'https://x/uv.tar.gz', 'sha256' => 'abc'],
        ]]]];
        check(HermesInstall::uvPin($lock, 'linux-x64') === ['version' => '0.12.3', 'url' => 'https://github.com/astral-sh/uv/releases/download/0.12.3/uv-x86_64-unknown-linux-gnu.tar.gz', 'sha256' => $sha], 'uv pin');
        check(HermesInstall::uvPin($lock, 'linux-arm64') === null && HermesInstall::uvPin($lock, 'darwin-x64') === null && HermesInstall::uvPin($lock, 'darwin-arm64') === null, 'plain http, a bad sha256 or no artifact must not be a pin');
        check(HermesInstall::pythonPin($lock) === '3.14' && HermesInstall::pythonPin(['packages' => ['python' => ['version' => '3.13']]]) === '3.13' && HermesInstall::pythonPin([]) === '', 'python pin');
        $p = HermesInstall::buildProcess('v0.22.2', false);
        check($p[0] === PHP_BINARY && $p[1] === '-r' && strpos($p[2], 'require ' . var_export(dirname(__DIR__) . '/pikkumies/lib/HermesInstall.php', true)) === 0
            && strpos($p[2], "HermesInstall::build('v0.22.2', false)") !== false, 'background process: ' . json_encode($p));
        $env = HermesInstall::bootstrapEnv();
        $home = Config::root() . '/local/hermes';
        check($env === ['HERMES_HOME' => $home, 'UV_NO_CONFIG' => '1', 'UV_PYTHON_INSTALL_DIR' => "$home/bootstrap-python", 'UV_CACHE_DIR' => "$home/cache/uv"], 'everything the bootstrap writes stays under HERMES_HOME: ' . json_encode($env));
    },
    'hermes build: the uv steps run in HERMES_HOME, so a build started from a directory the account cannot read finishes, and a failed uv step leaves its error in the install log' => function () {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            skip('root reads every directory; checked as an ordinary account');
        }
        $here = getcwd();
        $locked = testTempDir('pk-locked-cwd');
        $w = hermesTWorld();
        $f = hermesTWorld();
        try {
            hermesTIn($w, function () use ($w, $locked, $here) {
                chdir($locked);
                chmod($locked, 0);
                $msg = '';
                try {
                    $msg = HermesInstall::ensure();
                } finally {
                    chmod($locked, 0700);
                    chdir($here);
                }
                check(strpos($msg, 'building ') === 0, 'ensure from an unreadable directory must start a build: ' . $msg);
                hermesTWaitReady($w);
                check(HermesInstall::isComplete(), 'a build started from an unreadable directory must finish: ' . @file_get_contents($w['root'] . '/local/install.log'));
            });
            hermesTIn($f, function () use ($f) {
                HermesInstall::ensure();
                $log = '';
                for ($i = 0; $i < 300 && strpos($log, 'failed:') === false; $i++) {
                    usleep(100000);
                    $log = (string) @file_get_contents($f['root'] . '/local/install.log');
                }
                check(strpos($log, "error: fake find failure\n") !== false && strpos($log, 'failed: uv found no bootstrap Python 3.14') !== false,
                    'a failed uv python find must leave its own error in the install log: ' . $log);
            }, ['PK_FAKE_FIND_FAIL' => '1']);
        } finally {
            chdir($here);
            @chmod($locked, 0700);
            testRmTree($locked);
            testRmTree($w['t']);
            testRmTree($f['t']);
        }
    },
    'hermes install: an unmodified checkout of the newest release, bootstrapped by pinned uv + pm.cli install, nothing outside pikkumies/' => function () {
        $w = hermesTWorld();
        try {
            hermesTIn($w, function () use ($w) {
                $msg = HermesInstall::ensure();
                check($msg === 'building v0.10.0 in the background (log: ' . Config::shown($w['root'] . '/local/install.log') . ')', 'ensure: ' . $msg);
                hermesTWaitReady($w);
                $tree = $w['root'] . '/hermes';
                $home = $w['root'] . '/local/hermes';
                $target = HermesInstall::target();
                check(is_dir("$tree/.git") && HermesInstall::head() === $w['release'], 'the v0.10.0 release must be checked out');
                foreach (['tests', 'website', 'apps'] as $d) {
                    check(is_file("$tree/$d/keep.txt"), "$d/ was stripped: vanilla keeps the whole tree");
                }
                check(is_executable("$home/tools/uv-0.0.1-$target/uv"), 'the pinned uv must be staged, flattened, in the pm store slot');
                check(!glob("$home/tools/.bootstrap-*"), 'the staging directory must be removed');
                $log = (string) file_get_contents($w['log']);
                $cfg = " | PYDIR=$home/bootstrap-python | CACHE=$home/cache/uv | NOCONFIG=1";
                check(strpos($log, "uv python install --no-bin --no-registry 3.14$cfg\n") !== false && strpos($log, "uv python find --managed-python 3.14$cfg\n") !== false, 'uv bootstrap steps: ' . $log);
                check(substr_count($log, "pm -m pm.cli install --without agent-browser --without cua-driver | cwd=$tree | HERMES_HOME=$home | RUNTIME_DIR=false\n") === 1, 'pm.cli install once, in the tree, our HERMES_HOME, no inherited HERMES_RUNTIME_DIR: ' . $log);
                check(substr_count($log, "pm -m pm.cli install --extra ddgs | cwd=$tree | HERMES_HOME=$home | RUNTIME_DIR=false\n") === 1, 'the ddgs package joins the venv as its own call (ADR-0082): ' . $log);
                check(strpos($log, 'install --extra ddgs') > strpos($log, 'install --without agent-browser'), 'the ddgs extra runs after the full default closure: ' . $log);
                check(strpos($log, 'SETUP SCRIPT RAN') === false, 'upstream setup-hermes.sh must never run');
                check(!file_exists("$tree/venv") && is_file($w['root'] . '/include/.hermes-ready') && !file_exists("$tree/.hermes-ready"), 'no venv; the marker lives outside the tree');
                check(HermesInstall::isComplete() && HermesInstall::bin() === "$tree/.hermes/bin/hermes" && HermesInstall::sourceDir() === $tree, 'complete install not recognised');
                check(array_values(array_diff((array) scandir($w['home']), ['.', '..'])) === [], 'nothing may be written to HOME (rc files, ~/.local/bin): ' . json_encode(scandir($w['home'])));
                $st = HermesInstall::status();
                check($st['rev'] === 'v0.10.0' && $st['clean'] === true && $st['official'] === true && $st['sha'] === substr($w['release'], 0, 10), 'status: ' . json_encode($st));
                check(HermesInstall::origin() === $w['repo'], 'origin: ' . HermesInstall::origin());
                // The shallow tag clone can move to a newer release the way an update does (fetch + detach).
                $g = 'git -C ' . escapeshellarg($w['work']) . ' -c user.name=t -c user.email=t@t -c tag.gpgsign=false ';
                hermesTSh($g . 'tag v0.11.0');
                hermesTSh('git -C ' . escapeshellarg($w['work']) . ' push -q ' . escapeshellarg($w['t'] . '/remote.git') . ' v0.11.0');
                hermesTSh('git -C ' . escapeshellarg($tree) . ' fetch -q --depth 1 origin tag v0.11.0');
                hermesTSh('git -C ' . escapeshellarg($tree) . ' -c advice.detachedHead=false checkout -q --detach v0.11.0');
                check(HermesInstall::head() === hermesTSh($g . 'rev-parse v0.11.0^{commit}'), 'the shallow release clone could not move to a newer tag');
                check(HermesInstall::isComplete(), 'an update must not make the install look incomplete (marker outside the tree)');
            }, ['HERMES_RUNTIME_DIR' => '/elsewhere/tools']);
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes install: a uv download whose sha256 differs from pm/lock.json stops the build; nothing is staged or run' => function () {
        $w = hermesTWorld(true);
        try {
            hermesTIn($w, function () use ($w) {
                ob_start();
                $code = HermesInstall::build('v0.10.0');
                $out = (string) ob_get_clean();
                $target = HermesInstall::target();
                check($code === 1 && strpos($out, 'hermes v0.10.0: failed: sha256 mismatch for uv (got ' . hash_file('sha256', $w['t'] . '/uv.tar.gz') . ', pinned ' . str_repeat('0', 64) . ')') !== false, 'build: ' . $out);
                check(!file_exists($w['root'] . "/local/hermes/tools/uv-0.0.1-$target") && !glob($w['root'] . '/local/hermes/tools/.bootstrap-*'), 'nothing may be staged');
                check(!is_file($w['log']) && !is_file($w['root'] . '/include/.hermes-ready') && !HermesInstall::isComplete(), 'no uv, no pm, no marker');
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes install log: "build started" and "ready" both land in local/install.log, in order, in the same unwritten-over file (D140/D169)' => function () {
        $w = hermesTWorld();
        try {
            hermesTIn($w, function () use ($w) {
                $msg = HermesInstall::ensure();
                check(strpos($msg, 'building v0.10.0 in the background') === 0, 'ensure: ' . $msg);
                hermesTWaitReady($w);
                $log = (string) file_get_contents($w['root'] . '/local/install.log');
                $started = strpos($log, 'hermes v0.10.0: build started ');
                $ready = strpos($log, 'hermes v0.10.0: ready ');
                check($started === 0, 'the log must start with "build started": ' . $log);
                check($ready !== false && $ready > $started, '"ready" must still be in the same file, after "build started": nothing truncated it away in between: ' . $log);
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes install log: a failed build (bad sha256) never writes ": ready" to local/install.log, even though the file exists (D140 negative case)' => function () {
        $w = hermesTWorld(true);
        try {
            hermesTIn($w, function () use ($w) {
                $msg = HermesInstall::ensure();
                check(strpos($msg, 'building v0.10.0 in the background') === 0, 'ensure: ' . $msg);
                $log = $w['root'] . '/local/install.log';
                for ($i = 0; $i < 300; $i++) {
                    clearstatcache();
                    if (is_file($log) && strpos((string) file_get_contents($log), 'failed:') !== false) {
                        break;
                    }
                    usleep(100000);
                }
                $text = (string) @file_get_contents($log);
                check(strpos($text, 'failed: sha256 mismatch') !== false, 'the background build must log its failure: ' . $text);
                check(strpos($text, ': ready') === false, 'a failed build must never log ": ready", checksum verification failed first: ' . $text);
                check(!is_file($w['root'] . '/include/.hermes-ready'), 'no marker on a failed build');
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes install: a full pm install that fails once runs once more and ends ready' => function () {
        $w = hermesTWorld();
        try {
            mkdir($w['root'] . '/include', 0700, true);
            hermesTIn($w, function () use ($w) {
                ob_start();
                $code = HermesInstall::build('v0.10.0');
                $out = (string) ob_get_clean();
                $log = (string) file_get_contents($w['log']);
                check($code === 0 && is_file($w['root'] . '/include/.hermes-ready'), 'build must finish with a marker: ' . $out);
                check(substr_count($log, 'pm -m pm.cli install --without agent-browser --without cua-driver | cwd=') === 2, 'full install must run twice: ' . $log);
                check(substr_count($log, 'pm -m pm.cli install --extra ddgs | cwd=') === 1, 'extra must run once: ' . $log);
                check(strpos($out, 'hermes v0.10.0: pm install exited 1, running it once more') !== false && strpos($out, 'failed:') === false, 'no failure verdict between attempts: ' . $out);
                check(substr_count($out, ': ready') === 1, 'only one ready verdict: ' . $out);
                $lines = explode("\n", trim($out));
                check(strpos(end($lines), ': ready') !== false, 'ready must be the last line: ' . $out);
            }, ['PK_FAKE_PM_FAIL_ONCE' => $w['t'] . '/pm-failed']);
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes install: the ddgs extra that fails once runs once more without repeating the full install' => function () {
        $w = hermesTWorld();
        try {
            mkdir($w['root'] . '/include', 0700, true);
            hermesTIn($w, function () use ($w) {
                ob_start();
                $code = HermesInstall::build('v0.10.0');
                $out = (string) ob_get_clean();
                $log = (string) file_get_contents($w['log']);
                check($code === 0 && is_file($w['root'] . '/include/.hermes-ready'), 'build must finish with a marker: ' . $out);
                check(substr_count($log, 'pm -m pm.cli install --without agent-browser --without cua-driver | cwd=') === 1, 'full install must run once: ' . $log);
                check(substr_count($log, 'pm -m pm.cli install --extra ddgs | cwd=') === 2, 'extra must run twice: ' . $log);
                check(strpos($out, 'hermes v0.10.0: pm install --extra ddgs exited 1, running it once more') !== false && strpos($out, 'failed:') === false, 'extra retry must have no failure verdict: ' . $out);
                check(substr_count($out, ': ready') === 1, 'only one ready verdict: ' . $out);
                $lines = explode("\n", trim($out));
                check(strpos(end($lines), ': ready') !== false, 'ready must be the last line: ' . $out);
            }, ['PK_FAKE_PM_FAIL_ONCE' => $w['t'] . '/pm-failed', 'PK_FAKE_PM_FAIL_MATCH' => '--extra ddgs']);
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes install: the ddgs extra that fails twice ends in one final failure line with no marker' => function () {
        $w = hermesTWorld();
        try {
            mkdir($w['root'] . '/include', 0700, true);
            hermesTIn($w, function () use ($w) {
                ob_start();
                $code = HermesInstall::build('v0.10.0');
                $out = (string) ob_get_clean();
                $log = (string) file_get_contents($w['log']);
                check($code === 1 && !is_file($w['root'] . '/include/.hermes-ready'), 'build must fail without a marker: ' . $out);
                check(substr_count($log, 'pm -m pm.cli install --without agent-browser --without cua-driver | cwd=') === 1, 'full install must run once: ' . $log);
                check(substr_count($log, 'pm -m pm.cli install --extra ddgs | cwd=') === 2, 'extra must stop after two attempts: ' . $log);
                check(substr_count($out, 'failed:') === 1, 'only one failure verdict: ' . $out);
                $lines = explode("\n", trim($out));
                check(end($lines) === 'hermes v0.10.0: failed: pm install --extra ddgs', 'failure must be the last line: ' . $out);
            }, ['PK_FAKE_PM_FAIL_ALWAYS' => '--extra ddgs']);
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes install: hermes.lazyInstalls keeps the optional tools; pm failing twice leaves no marker; the staged uv is reused' => function () {
        $w = hermesTWorld();
        try {
            mkdir($w['root'] . '/include', 0700, true);
            hermesTIn($w, function () use ($w) {
                ob_start();
                $code = HermesInstall::build('v0.10.0', true);
                ob_end_clean();
                check($code === 0 && is_file($w['root'] . '/include/.hermes-ready') && preg_match('/^pm -m pm\.cli install \| cwd=/m', (string) file_get_contents($w['log'])) === 1, 'optional tools: no --without, ready marker written');
                rename($w['root'] . '/hermes', $w['t'] . '/first');
                unlink($w['t'] . '/uv.tar.gz'); // a second download would now fail
                file_put_contents($w['log'], '');
                hermesTFake($w['bin'] . '/boot-python', 'file_put_contents(getenv("PK_FAKE_LOG"), "pm " . implode(" ", array_slice($argv, 1)) . " | cwd=" . getcwd() . "\n", FILE_APPEND); exit(1);');
                ob_start();
                $code = HermesInstall::build('v0.10.0');
                $out = (string) ob_get_clean();
                check($code === 1 && strpos($out, 'hermes v0.10.0: failed: pm install') !== false && !is_file($w['root'] . '/include/.hermes-ready'), 'pm failure: ' . $out);
                $log = (string) file_get_contents($w['log']);
                check(substr_count($log, 'pm -m pm.cli install --without agent-browser --without cua-driver | cwd=') === 2, 'full install must stop after two attempts: ' . $log);
                check(substr_count($out, 'failed:') === 1, 'only one failure verdict: ' . $out);
                $lines = explode("\n", trim($out));
                check(end($lines) === 'hermes v0.10.0: failed: pm install', 'failure must be the last line: ' . $out);
                check(strpos($log, '--extra') === false, 'no extra after full install fails: ' . $log);
                check(strpos($log, 'uv python install') !== false, 'the staged uv must be reused without a download: ' . $out);
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes ensure: a complete install is left alone, no git, no uv, no pm install; the daily update runs only upstream gc (ADR-0114)' => function () {
        $w = hermesTWorld();
        try {
            hermesTFake($w['bin'] . '/git', 'file_put_contents(getenv("PK_FAKE_LOG"), "git called\n", FILE_APPEND); exit(1);');
            $tree = hermesTFakeComplete($w);
            hermesTIn($w, function () use ($w, $tree) {
                // A healthy install has every checked key in its source; only a tree that lacks one is looked at with git (refusedNewerRelease).
                foreach (HermesInstall::configFacts() as $fact) {
                    @mkdir(dirname("$tree/{$fact[0]}"), 0700, true);
                    file_put_contents("$tree/{$fact[0]}", (is_file("$tree/{$fact[0]}") ? file_get_contents("$tree/{$fact[0]}") : '') . $fact[1] . "\n");
                }
                $msg = HermesInstall::ensure(true);
                check($msg === 'installed (pikkumies/hermes; updates: `pikkumies run update`)', 'ensure: ' . $msg);
                check(@file_get_contents($w['log']) === "hermes pm gc\n", 'a complete install must run nothing but upstream gc: ' . @file_get_contents($w['log']));
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes ensure: once the tree is complete, unchanged trees set aside earlier are removed; one with the person\'s changes or no checkout stays' => function () {
        $w = hermesTWorld();
        try {
            $tree = hermesTCompleteAt($w, 'v0.22.4', true);
            $r = $w['root'];
            foreach (['hermes.broken-20261110T000000Z', 'hermes.refused-v9.0.0-20261111T000000Z', 'hermes.broken-20261111T000000Z'] as $n) {
                hermesTSh('cp -a ' . escapeshellarg($tree) . ' ' . escapeshellarg("$r/$n"));
            }
            file_put_contents("$r/hermes.broken-20261111T000000Z/mine.patch", "user work\n");
            mkdir("$r/hermes.broken-20261112T000000Z");
            file_put_contents("$r/hermes.broken-20261112T000000Z/partial", "x\n");
            mkdir("$r/hermes.broken-20261109T000000Z.deleting/sub", 0700, true);
            symlink($tree, "$r/hermes.broken-20261113T000000Z");
            hermesTIn($w, function () use ($w, $r) {
                $msg = HermesInstall::ensure(true);
                check(strpos($msg, 'installed (pikkumies/hermes; updates: `pikkumies run update`); removed ') === 0
                    && strpos($msg, 'hermes.broken-20261110T000000Z') !== false && strpos($msg, 'hermes.refused-v9.0.0-20261111T000000Z') !== false
                    && strpos($msg, 'hermes.broken-20261109T000000Z') !== false && strpos($msg, '(unchanged copies of the public release)') !== false, 'ensure: ' . $msg);
                check(!file_exists("$r/hermes.broken-20261110T000000Z") && !file_exists("$r/hermes.refused-v9.0.0-20261111T000000Z")
                    && !file_exists("$r/hermes.broken-20261109T000000Z.deleting") && !glob("$r/*.deleting"), 'unchanged asides must be gone');
                check(file_get_contents("$r/hermes.broken-20261111T000000Z/mine.patch") === "user work\n" && is_file("$r/hermes.broken-20261112T000000Z/partial")
                    && is_link("$r/hermes.broken-20261113T000000Z"), 'an aside with the person\'s changes, without a checkout, or a symlink must stay');
                $log = file($r . '/local/hermes-heal.log', FILE_IGNORE_NEW_LINES);
                check(count($log) === 3 && strpos($log[0], ' removed hermes.') !== false && strpos($log[0], 'an unchanged copy of the public release; the tree is complete') !== false, 'log: ' . json_encode($log));
                check(HermesInstall::isComplete() && HermesInstall::status()['rev'] === 'v0.22.4', 'the tree must stay');
                check(HermesInstall::ensure(true) === 'installed (pikkumies/hermes; updates: `pikkumies run update`)', 'nothing left to remove');
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes ensure: unattended moves an incomplete tree aside and builds again once, leaves it when an earlier aside exists, and refuses on root without setpriv' => function () {
        $w = hermesTWorld();
        try {
            $tree = $w['root'] . '/hermes';
            mkdir("$tree/.git", 0700, true);
            file_put_contents("$tree/mine.patch", "user work\n");
            hermesTIn($w, function () use ($w, $tree) {
                $msg = HermesInstall::ensure(true);
                $aside = glob($w['root'] . '/hermes.broken-*');
                check(count($aside) === 1 && strpos($msg, 'moved the incomplete tree to ' . basename($aside[0])) === 0, 'ensure: ' . $msg);
                check(file_get_contents($aside[0] . '/mine.patch') === "user work\n", 'the moved tree lost the user file');
                check(strpos((string) @file_get_contents($w['root'] . '/local/hermes-heal.log'), 'moved an incomplete tree to ' . basename($aside[0])) !== false, 'no heal log line');
                hermesTWaitReady($w);
                check(HermesInstall::isComplete(), 'the daily rebuild must finish the tree');
            });
            testRmTree($tree);
            mkdir("$tree/.git", 0700, true);
            file_put_contents("$tree/mine.patch", "second\n");
            hermesTIn($w, function () use ($w, $tree) {
                @unlink(HermesInstall::markerFile());
                $msg = HermesInstall::ensure(true);
                check(strpos($msg, 'not complete: pikkumies/hermes is left from a build that failed or stopped') === 0 && strpos($msg, 'run `pikkumies install`') !== false, 'second: ' . $msg);
                check(file_get_contents("$tree/mine.patch") === "second\n" && count(glob($w['root'] . '/hermes.broken-*')) === 1, 'an earlier aside means no second automatic rebuild');
            });
            rename($tree, $w['t'] . '/gone');
            @unlink($w['root'] . '/local/install.log'); // the first rebuild's log; the next part checks that nothing starts
            hermesTIn($w, function () use ($w) {
                CronTick::$setprivPresentOverride = false;
                $msg = HermesInstall::ensure(true, true);
                check($msg === 'not installed: root is available and setpriv is missing, so no unattended build (ADR-0025); run `pikkumies install`', 'ensure: ' . $msg);
                usleep(300000);
                check(!file_exists($w['root'] . '/hermes') && !file_exists($w['root'] . '/local/install.log'), 'nothing may be started');
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes ensure: install moves an incomplete tree aside (never deletes it) and builds again; not while Hermes runs from it' => function () {
        $w = hermesTWorld();
        try {
            $tree = $w['root'] . '/hermes';
            mkdir("$tree/.git", 0700, true);
            file_put_contents("$tree/mine.patch", "user work\n");
            hermesTIn($w, function () use ($w, $tree) {
                $session = HermesInstall::lock(false);
                $msg = HermesInstall::ensure();
                fclose($session);
                check(strpos($msg, 'not complete, and a Hermes process still runs from pikkumies/hermes') === 0, 'in use: ' . $msg);
                check(is_file("$tree/mine.patch") && !glob($w['root'] . '/hermes.broken-*'), 'an in-use tree must stay where it is');
                $msg = HermesInstall::ensure();
                $aside = glob($w['root'] . '/hermes.broken-*');
                check(count($aside) === 1 && preg_match('/^hermes\.broken-\d{8}T\d{6}Z$/', basename($aside[0])) === 1, 'aside: ' . json_encode($aside));
                check(file_get_contents($aside[0] . '/mine.patch') === "user work\n", 'the moved tree lost the user file');
                check($msg === 'moved the incomplete tree to ' . basename($aside[0]) . ' (remove it when it is not needed); building v0.10.0 in the background (log: ' . Config::shown($w['root'] . '/local/install.log') . ')', 'ensure: ' . $msg);
                hermesTWaitReady($w);
                check(HermesInstall::isComplete() && !is_file("$tree/mine.patch"), 'the new build must be a fresh clone');
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes ensure: a complete, unmodified, never-verified release newer than NEWEST_CHECKED that lacks a checked key is moved aside and rebuilt at the checked release, by install and by the daily update' => function () {
        foreach ([false, true] as $unattended) {
            $w = hermesTWorld();
            try {
                $tree = hermesTCompleteAt($w, 'v9.0.0', true);
                hermesTIn($w, function () use ($w, $tree, $unattended) {
                    check(HermesInstall::isComplete() && HermesInstall::refusedNewerRelease() === 'v9.0.0', 'the refused release must be recognised');
                    $msg = HermesInstall::ensure($unattended);
                    $aside = glob($w['root'] . '/hermes.refused-v9.0.0-*');
                    check(count($aside) === 1 && preg_match('/^hermes\.refused-v9\.0\.0-\d{8}T\d{6}Z$/', basename($aside[0])) === 1, 'aside: ' . json_encode($aside));
                    check(is_dir($aside[0] . '/.git'), 'the moved tree must be kept whole');
                    check(strpos($msg, 'moved the v9.0.0 tree Pikkumies cannot start to ' . basename($aside[0]) . ' (remove it when it is not needed); building v0.10.0 in the background') === 0, 'ensure: ' . $msg);
                    $log = file($w['root'] . '/local/hermes-heal.log', FILE_IGNORE_NEW_LINES);
                    check(count($log) === 1 && strpos($log[0], 'moved v9.0.0 (newer than ' . HermesInstall::NEWEST_CHECKED . ', missing browser.restrict_evaluate) to ' . basename($aside[0]) . ', building v0.10.0') !== false, 'heal log: ' . json_encode($log));
                    hermesTWaitReady($w);
                    check(HermesInstall::isComplete() && HermesInstall::status()['rev'] === 'v0.10.0', 'rebuilt at: ' . json_encode(HermesInstall::status()));
                    check(file_get_contents($w['root'] . '/local/hermes/sessions/one.json') === "{\"mine\":1}\n", 'HERMES_HOME data must not be touched');
                    // The refused tree is an unchanged copy of its public release, so once the rebuild is complete it is removed (amendment 2026-11-13).
                    $again = HermesInstall::ensure($unattended);
                    check($again === 'installed (pikkumies/hermes; updates: `pikkumies run update`); removed ' . basename($aside[0]) . ' (unchanged copies of the public release)'
                        && !glob($w['root'] . '/hermes.refused-*') && count(file($w['root'] . '/local/hermes-heal.log')) === 2, 'a healed install removes the refused copy: ' . $again);
                    check(HermesInstall::ensure($unattended) === 'installed (pikkumies/hermes; updates: `pikkumies run update`)', 'a healed install is left alone afterwards');
                });
            } finally {
                testRmTree($w['t']);
            }
        }
    },
    'hermes ensure: a refused release that passed verify() before a Hermes update moved it forward (loose annotated tag, older verified commit) is named by doctor and the start, left alone by every run but `pikkumies install`, and rebuilt by that one' => function () {
        $w = hermesTWorld();
        try {
            $tree = hermesTCompleteAt($w, 'v9.0.0', true);
            // The shape a Hermes update leaves: HEAD on the release commit, the tag a loose annotated ref (the clone's packed one is gone).
            $g = 'git -C ' . escapeshellarg($tree) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false -c tag.gpgsign=false ';
            hermesTSh($g . 'tag -d v9.0.0');
            hermesTSh($g . 'tag -a v9.0.0 -m release');
            check(is_file("$tree/.git/refs/tags/v9.0.0") && strpos((string) @file_get_contents("$tree/.git/packed-refs"), 'refs/tags/v9.0.0') === false, 'the tag must be loose, not packed');
            hermesTIn($w, function () use ($w, $tree) {
                // A start that passed on an older commit (v0.22.5 before the update), under today's checks.
                file_put_contents($w['root'] . '/local/hermes-verified.json', json_encode(['commit' => str_repeat('a', 40), 'checks' => HermesInstall::checksId()]) . "\n");
                check(HermesInstall::refusedNewerRelease() === 'v9.0.0', 'recognised: ' . json_encode(HermesInstall::refusedNewerRelease()));
                check(strpos(HermesInstall::refusedFix(), 'Hermes v9.0.0 is newer than the release Pikkumies has checked (v' . HermesInstall::NEWEST_CHECKED . '): run `pikkumies install` to rebuild Hermes') === 0,
                    'doctor and the refused start must name the way back: ' . HermesInstall::refusedFix());
                foreach ([[false], [true], [false, false, false, false]] as $args) {
                    $msg = call_user_func_array(['HermesInstall', 'ensure'], $args);
                    check(strpos($msg, 'installed (pikkumies/hermes; updates: `pikkumies run update`); Hermes v9.0.0 is newer') === 0 && strpos($msg, 'run `pikkumies install`') !== false, 'left alone and said so: ' . $msg);
                    check(is_dir("$tree/.git") && !glob($w['root'] . '/hermes.refused-*') && !file_exists($w['root'] . '/local/hermes-heal.log'), 'the tree must stay where it is');
                }
                $msg = HermesInstall::ensure(false, false, false, true);
                $aside = glob($w['root'] . '/hermes.refused-v9.0.0-*');
                check(count($aside) === 1 && is_dir($aside[0] . '/.git'), 'install keeps the old tree whole beside the new: ' . json_encode($aside));
                check(strpos($msg, 'moved the v9.0.0 tree Pikkumies cannot start to ' . basename($aside[0]) . ' (remove it when it is not needed); building v0.10.0 in the background') === 0, 'install: ' . $msg);
                hermesTWaitReady($w);
                check(HermesInstall::isComplete() && HermesInstall::status()['rev'] === 'v0.10.0', 'rebuilt at: ' . json_encode(HermesInstall::status()));
                check(file_get_contents($w['root'] . '/local/hermes/sessions/one.json') === "{\"mine\":1}\n", 'HERMES_HOME data must not be touched');
                check(HermesInstall::refusedNewerRelease() === '' && HermesInstall::refusedFix() === '', 'the rebuilt tree is not refused');
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes room: the rebuild of a refused release is sized from that tree, not a fresh build, so the daily update can heal a full-size install' => function () {
        // QA account on 2026-11-03: 150,000 soft files, 75,437 in use (a v0.22.6 tree of 23,360 files plus its HERMES_HOME).
        $files = ['soft' => 150000, 'used' => 75437];
        check(strpos(HermesInstall::roomProblem($files, null, null, true), 'Hermes needs about 65,000 files') === 0, 'a fresh build must still keep the reserve');
        check(HermesInstall::roomProblem($files, null, null, true, [2 * 23360, 917 * 1048576]) === '', 'the measured rebuild (2 x 23,360 entries) fits');
        check(strpos(HermesInstall::roomProblem(['soft' => 30000, 'used' => 20000], null, null, true, [23360, 0]), 'Hermes needs about 23,360 files') === 0, 'a rebuild that does not fit names its own size');
        check(strpos(HermesInstall::roomProblem(null, 100 * 1048576, null, false, [100, 400 * 1048576]), 'Hermes needs about 0.4 GB') === 0, 'bytes too');
        $d = testTempDir('pk-hermes-size');
        try {
            mkdir("$d/a/b", 0700, true);
            file_put_contents("$d/a/one", '12345');
            file_put_contents("$d/a/b/two", '123');
            symlink("$d/a/one", "$d/link");
            check(HermesInstall::treeSize($d) === [5, 8 + filesize("$d/a") + filesize("$d/a/b")], 'treeSize: ' . json_encode(HermesInstall::treeSize($d)));
        } finally {
            testRmTree($d);
        }
    },
    'hermes ensure: with no room to keep a refused release aside, an unchanged copy of the public tag (only build output added) is deleted and rebuilt; anything else stays' => function () {
        // Quota as `quota -s` prints it: files used, soft, hard after the three block columns. Room: unattended keeps 10% free.
        $quota = function ($used, $soft) {
            return function () use ($used, $soft) {
                return "Disk quotas for user t (uid 1000):\n     Filesystem   space   quota   limit   grace   files   quota   limit   grace\n      /dev/sdb    10G    300G    375G      $used  $soft  " . ($soft * 2) . "\n";
            };
        };
        $cases = [
            'deleted' => [null, true],
            'an ignored file that is not build output' => [function ($tree) { file_put_contents("$tree/install-stamp.json", "{}\n"); }, false],
            'a plugin the person put in the tree\'s .hermes/plugins' => [function ($tree) { mkdir("$tree/.hermes/plugins/mine", 0700, true); file_put_contents("$tree/.hermes/plugins/mine/plugin.yaml", "name: mine\n"); }, false],
            'a symlink in .hermes' => [function ($tree) { symlink($tree . '/README', "$tree/.hermes/bin/extra"); }, false],
            'no room even after deleting' => ['tight', false],
        ];
        foreach ($cases as $name => list($change, $deleted)) {
            $w = hermesTWorld();
            try {
                $tree = hermesTCompleteAt($w, 'v9.0.0', true);
                @mkdir($w['home'] . '/.hermes', 0700);
                file_put_contents($w['home'] . '/.hermes/mine', "keep\n");
                list($entries) = HermesInstall::treeSize($tree);
                // Moving aside needs 2 x entries, deleting 1 x: 10,000 soft files (9,000 usable unattended), so room for one only.
                $used = $change === 'tight' ? 9000 - $entries + 1 : 9000 - $entries - $entries / 2;
                if (is_callable($change)) {
                    $change($tree);
                }
                Quota::$live = $quota((int) $used, 10000);
                try {
                    hermesTIn($w, function () use ($w, $tree, $name, $deleted) {
                        $msg = HermesInstall::ensure(true);
                        if ($deleted) {
                            check(strpos($msg, 'deleted the v9.0.0 tree Pikkumies cannot start (an unchanged copy of the public release; no room to keep it aside); building v0.10.0') === 0, "$name: ensure: $msg");
                            check(!glob($w['root'] . '/hermes.refused-*'), "$name: nothing may be left aside");
                            $log = file($w['root'] . '/local/hermes-heal.log', FILE_IGNORE_NEW_LINES);
                            check(count($log) === 1 && strpos($log[0], 'deleted v9.0.0 (newer than ' . HermesInstall::NEWEST_CHECKED . ', missing browser.restrict_evaluate), an unchanged copy of the public tag, no room to keep it aside, building v0.10.0') !== false, "$name: log: " . json_encode($log));
                            hermesTWaitReady($w);
                            check(HermesInstall::status()['rev'] === 'v0.10.0', "$name: rebuilt at " . json_encode(HermesInstall::status()));
                        } else {
                            check(strpos($msg, 'not installed: Hermes needs about') === 0, "$name: ensure: $msg");
                            check(HermesInstall::isComplete() && HermesInstall::status()['rev'] === 'v9.0.0' && !glob($w['root'] . '/hermes.refused-*')
                                && !file_exists($w['root'] . '/local/hermes-heal.log'), "$name: the tree must stay as it is");
                            check(strpos(HermesInstall::refusedFix(), 'Hermes v9.0.0 is newer than the release Pikkumies has checked (v' . HermesInstall::NEWEST_CHECKED . '): run `pikkumies install` to rebuild Hermes') === 0, "$name: doctor and start must name the fix: " . HermesInstall::refusedFix());
                        }
                        check(file_get_contents($w['root'] . '/local/hermes/sessions/one.json') === "{\"mine\":1}\n" && file_get_contents($w['home'] . '/.hermes/mine') === "keep\n", "$name: HERMES_HOME and ~/.hermes must not be touched");
                    });
                } finally {
                    Quota::$live = null;
                }
            } finally {
                testRmTree($w['t']);
            }
        }
    },
    'hermes build output: what a build adds inside a release checkout, and nothing else' => function () {
        $d = testTempDir('pk-hermes-dot');
        try {
            mkdir("$d/.hermes/bin", 0700, true);
            file_put_contents("$d/.hermes/bin/hermes", "#!/bin/sh\n");
            file_put_contents("$d/.hermes/bin/hermes-acp", "#!/bin/sh\n");
            check(HermesInstall::dotHermesOnlyBuilt("$d/.hermes"), 'the bootstrap launchers alone');
            mkdir("$d/.hermes/plugins");
            check(!HermesInstall::dotHermesOnlyBuilt("$d/.hermes"), 'a plugins directory is the person\'s');
            rmdir("$d/.hermes/plugins");
            unlink("$d/.hermes/bin/hermes");
            mkdir("$d/.hermes/bin/hermes");
            check(!HermesInstall::dotHermesOnlyBuilt("$d/.hermes"), 'a known name of the wrong kind');
        } finally {
            testRmTree($d);
        }
        foreach (['.hermes/', '.hermes/bin/hermes', 'hermes_cli/web_dist/', 'node_modules/', 'web/node_modules/', '__pycache__/', 'tools/__pycache__/', 'x/y.pyc', '.hermes-bootstrap-complete', 'hermes_cli/_version.py'] as $p) {
            check(HermesInstall::isBuildOutput($p), "build output: $p");
        }
        foreach (['.env', 'notes.txt', 'tools/.hermes/', 'logs/', 'data/', 'install-stamp.json', '.pyc', 'hermes_cli/_version.py.bak', 'x/web_dist/'] as $p) {
            check(!HermesInstall::isBuildOutput($p), "not build output: $p");
        }
    },
    'hermes ensure: a refused release is left alone when it has the person\'s changes, is not newer than NEWEST_CHECKED, keeps every checked key, or has another origin' => function () {
        $cases = [
            'modified' => ['v9.0.0', true, function ($w, $tree) { file_put_contents("$tree/mine.patch", "user work\n"); }],
            'not newer' => ['v0.22.4', true, null],
            'keys kept' => ['v9.0.1', false, null],
            'other origin' => ['v9.0.0', true, function ($w, $tree) { hermesTSh('git -C ' . escapeshellarg($tree) . ' remote set-url origin https://example.invalid/fork.git'); }],
        ];
        foreach ($cases as $name => list($tag, $drop, $change)) {
            $w = hermesTWorld();
            try {
                $tree = hermesTCompleteAt($w, $tag, $drop);
                if ($change) {
                    $change($w, $tree);
                }
                hermesTIn($w, function () use ($w, $tree, $name) {
                    check(HermesInstall::refusedNewerRelease() === '' && HermesInstall::refusedFix() === '', "$name: must not count as refused");
                    foreach ([false, true] as $unattended) {
                        $msg = HermesInstall::ensure($unattended);
                        check(strpos($msg, 'installed (pikkumies/hermes') === 0, "$name: ensure: $msg");
                    }
                    check(is_dir("$tree/.git") && !glob($w['root'] . '/hermes.refused-*') && !glob($w['root'] . '/hermes.broken-*')
                        && !file_exists($w['root'] . '/local/hermes-heal.log'), "$name: the tree must stay where it is");
                });
            } finally {
                testRmTree($w['t']);
            }
        }
    },
    'hermes ensure: a build already running is left alone, nothing else is started' => function () {
        $w = hermesTWorld();
        try {
            mkdir($w['root'] . '/include', 0700, true);
            $h = fopen($w['root'] . '/include/.hermes-build.lock', 'c');
            flock($h, LOCK_EX);
            try {
                hermesTIn($w, function () use ($w) {
                    check(HermesInstall::building(), 'a held build lock must read as building');
                    $msg = HermesInstall::ensure();
                    check($msg === 'building in the background (log: ' . Config::shown($w['root'] . '/local/install.log') . ')', 'ensure: ' . $msg);
                    usleep(300000);
                    check(!file_exists($w['root'] . '/hermes') && !is_file($w['log']), 'a second build was started');
                });
            } finally {
                fclose($h);
            }
            hermesTIn($w, function () {
                check(!HermesInstall::building(), 'a released lock must not read as building');
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes lock: sessions share it; an update needs it alone; it frees when the handle closes' => function () {
        $t = testTempDir('pk-hermes-lock');
        HermesInstall::$root = $t;
        try {
            $a = HermesInstall::lock(false);
            $b = HermesInstall::lock(false);
            check(is_resource($a) && is_resource($b), 'two sessions must run at once');
            check(HermesInstall::lock(true) === null, 'an update must not start while a session runs');
            fclose($a);
            fclose($b);
            $u = HermesInstall::lock(true);
            check(is_resource($u), 'an update must get the lock once sessions ended');
            check(HermesInstall::lock(false) === null && HermesInstall::lock(true) === null, 'nothing else may start during an update');
            fclose($u);
            check(is_resource(HermesInstall::lock(false)), 'the lock must free when the update ends');
            check(is_file("$t/local/hermes.lock"), 'the lock file lives in local/');
        } finally {
            HermesInstall::$root = null;
            testRmTree($t);
        }
    },
    'hermes key check: names each config key whose text is gone from the installed source' => function () {
        $t = testTempDir('pk-hermes-keys');
        try {
            foreach (HermesInstall::CONFIG_FACTS as $fact) {
                @mkdir(dirname("$t/{$fact[0]}"), 0700, true);
                file_put_contents("$t/{$fact[0]}", (is_file("$t/{$fact[0]}") ? file_get_contents("$t/{$fact[0]}") : '') . $fact[1] . "\n");
            }
            check(HermesInstall::missingConfigKeys($t) === [], 'all present: ' . json_encode(HermesInstall::missingConfigKeys($t)));
            $f = "$t/hermes_cli/config_defaults.py";
            file_put_contents($f, str_replace('"adopt_external_logins":', '"adopt_logins":', file_get_contents($f)));
            unlink("$t/hermes_cli/_launchers.py");
            check(HermesInstall::missingConfigKeys($t) === ['auth.adopt_external_logins', 'cli.expose_on_path'], 'got ' . json_encode(HermesInstall::missingConfigKeys($t)));
        } finally {
            testRmTree($t);
        }
    },
    'hermes key check: every top-level key HermesConfig writes is in CONFIG_FACTS' => function () {
        $y = HermesConfig::renderYaml(['endpoint' => 'e', 'model' => 'm', 'key' => 'k'], ['/a'], ['pre_tool_call' => ['command' => 'x', 'failClosed' => true, 'timeout' => 5]], true, 'light')
            . HermesConfig::sessionsYaml(['sessions' => ['retentionDays' => 3]]);
        preg_match_all('/^([a-z_]+):/m', $y, $m);
        $covered = [];
        foreach (array_keys(HermesInstall::CONFIG_FACTS) as $key) {
            $covered[explode('.', $key)[0]] = true;
        }
        $missing = array_diff(array_unique($m[1]), array_keys($covered));
        check(count($m[1]) >= 15 && !$missing, 'HermesConfig writes keys the update check does not cover: ' . implode(', ', $missing));
    },
    'hermes origin: only the official repository counts' => function () {
        foreach (['https://github.com/NousResearch/hermes-agent.git', 'https://github.com/NousResearch/hermes-agent', 'git@github.com:NousResearch/hermes-agent.git', 'ssh://git@github.com/nousresearch/hermes-agent/'] as $ok) {
            check(HermesInstall::originOfficial($ok), "$ok must count as official");
        }
        foreach (['https://github.com/someone/hermes-agent.git', 'https://github.com/NousResearch/hermes-agent.git.evil', 'http://github.com/NousResearch/hermes-agent.git', 'https://github.com.evil/NousResearch/hermes-agent', '/home/u/hermes', ''] as $bad) {
            check(!HermesInstall::originOfficial($bad), "$bad must not count as official");
        }
    },
    'hermes start check: payloads left by killed checks are swept, a live check keeps its own' => function () {
        $root = testTempDir('pk-hook-sweep');
        $old = HermesInstall::$root;
        HermesInstall::$root = $root;
        try {
            @mkdir($root . '/local', 0700, true);
            $p = proc_open('exit 0', [], $pipes);
            $dead = proc_get_status($p)['pid'];
            proc_close($p);
            $live = function_exists('posix_getppid') ? posix_getppid() : 1;
            foreach ([$dead, $live, getmypid()] as $pid) file_put_contents($root . '/local/hook-check-' . $pid . '.json', '{}');
            file_put_contents($root . '/local/hook-check-notes.json', '{}');
            HermesInstall::sweepHookChecks();
            check(!is_file($root . '/local/hook-check-' . $dead . '.json'), 'a dead check payload was kept');
            check(is_file($root . '/local/hook-check-' . $live . '.json') && is_file($root . '/local/hook-check-' . getmypid() . '.json'), 'a live check payload was removed');
            check(is_file($root . '/local/hook-check-notes.json'), 'a file not named by a pid was removed');
        } finally {
            HermesInstall::$root = $old;
            testRmTree($root);
        }
    },
    'hermes 1: moved readers require modern evidence and a real browser refusal before a start is recorded' => function () {
        $w = hermesTWorld();
        try {
            hermesTIn($w, function () use ($w) {
                HermesInstall::ensure();
                hermesTWaitReady($w);
                $tree = HermesInstall::treeDir();
                $legacy = HermesInstall::checksId();
                mkdir("$tree/agent/shell_hooks");
                file_put_contents("$tree/agent/shell_hooks/spec.py", 'raw.get("fail_closed"');
                check(HermesInstall::checksId() !== $legacy, 'an older verification carried over');
                check(in_array('approvals.mode', HermesInstall::missingConfigKeys(), true), 'legacy approval shim accepted');
                mkdir("$tree/approval");
                mkdir("$tree/tools/builtin/files", 0700, true);
                copy("$tree/tools/approval_context.py", "$tree/approval/context.py");
                copy("$tree/tools/file_tools_write_guards.py", "$tree/tools/builtin/files/guards.py");
                unlink("$tree/tools/browser_tool_eval_policy.py");
                file_put_contents("$tree/tools/browser_use_cli.py", 'name="browser_exec", toolset="browser-use"');
                check(HermesInstall::missingConfigKeys() === [], 'modern readers not found');
                $problems = HermesInstall::checkBeforeStart();
                check(count($problems) === 1 && strpos($problems[0], 'browser_exec') !== false, 'unrelated block accepted: ' . json_encode($problems));
                check(HermesInstall::verifiedCommit() === '', 'unverified browser guard cached');
                check(!glob($w['root'] . '/local/hook-check-*'), 'browser check payload leaked');
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes start check: a moved checkout is verified once (keys + delete guard); a failing one is refused and not recorded' => function () {
        $w = hermesTWorld();
        try {
            hermesTIn($w, function () use ($w) {
                HermesInstall::ensure();
                hermesTWaitReady($w);
                $tree = $w['root'] . '/hermes';
                check(HermesInstall::verifiedCommit() === '', 'nothing verified yet');
                check(HermesInstall::checkBeforeStart() === [], 'a good checkout must be accepted: ' . json_encode(HermesInstall::checkBeforeStart()));
                check(HermesInstall::verifiedCommit() === $w['release'], 'the accepted commit must be recorded');
                $log = (string) file_get_contents($w['log']);
                check(strpos($log, 'hermes hooks test pre_tool_call --for-tool terminal --payload-file ') !== false && strpos($log, 'payload {"args":{"command":"mkfs.ext4 /tmp/pikkumies-hook-check"}}') !== false, 'the guard must be tested with mkfs: ' . $log);
                check(!glob($w['root'] . '/local/hook-check-*'), 'the payload file must be removed');
                // Same commit: no second run, even if the guard would now fail.
                testWithEnv(['PK_FAKE_HOOK_OUT' => "      parsed: <none>\n"], function () use ($w) {
                    file_put_contents($w['log'], '');
                    check(HermesInstall::checkBeforeStart() === [] && (string) file_get_contents($w['log']) === '', 'an unchanged checkout must not be re-checked');
                });
                // The checkout moves (an update or /update): checked again before anything starts.
                file_put_contents("$tree/local-edit.txt", "x\n");
                hermesTSh('git -C ' . escapeshellarg($tree) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false add -A');
                hermesTSh('git -C ' . escapeshellarg($tree) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false commit -q -m moved');
                $moved = HermesInstall::head();
                testWithEnv(['PK_FAKE_HOOK_OUT' => "      parsed: <none — hook contributed nothing to the dispatcher>\n"], function () use ($w) {
                    $p = HermesInstall::checkBeforeStart();
                    check($p === ['the delete guard did not block mkfs in `hermes hooks test` (exit 0)'], 'got ' . json_encode($p));
                    check(HermesInstall::verifiedCommit() === $w['release'], 'a failing commit must not be recorded');
                });
                $f = "$tree/hermes_cli/config_defaults.py";
                file_put_contents($f, str_replace('"auto_prune":', '"prune":', file_get_contents($f)));
                check(HermesInstall::checkBeforeStart() === ['Hermes no longer has the config key sessions.auto_prune'], 'a missing key must refuse the start');
                file_put_contents($f, str_replace('"prune":', '"auto_prune":', file_get_contents($f)));
                check(HermesInstall::checkBeforeStart() === [] && HermesInstall::verifiedCommit() === $moved, 'a fixed checkout is accepted and recorded');
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes start check: another unit failing closed first still passes when the guard itself logged its block in that run' => function () {
        $w = hermesTWorld();
        try {
            hermesTIn($w, function () use ($w) {
                HermesInstall::ensure();
                hermesTWaitReady($w);
                $logDir = HermesInstall::localDir() . '/logs/hooks';
                $other = "      parsed (Hermes wire shape): {\"action\": \"block\", \"message\": \"Pikkumies hook guard/feedback-send failed closed: timed out after 3s. Not run; tell the user this safety check is failing.\"}\n";
                // Only the guard problem is asserted: the key checks are covered by their own tests.
                $fails = true;
                $run = function (array $env) {
                    return in_array('the delete guard did not block mkfs in `hermes hooks test` (exit 0)', testWithEnv($env, function () {
                        return HermesInstall::verify();
                    }), true);
                };
                check($run(['PK_FAKE_HOOK_OUT' => $other]) === $fails, 'no guard row: the other unit\'s block is not the guard');
                check($run(['PK_FAKE_HOOK_OUT' => $other, 'PK_FAKE_HOOKLOG_DIR' => $logDir, 'PK_FAKE_HOOKLOG_ROW' => 'guard/guard-destructive:failed-closed']) === $fails, 'a guard that failed closed did not block');
                check($run(['PK_FAKE_HOOK_OUT' => $other, 'PK_FAKE_HOOKLOG_DIR' => $logDir, 'PK_FAKE_HOOKLOG_ROW' => 'guard/litter-check:block']) === $fails, 'another unit\'s block row is not the guard');
                check($run(['PK_FAKE_HOOK_OUT' => "      parsed: <none>\n", 'PK_FAKE_HOOKLOG_DIR' => $logDir, 'PK_FAKE_HOOKLOG_ROW' => 'guard/guard-destructive:block']) === $fails, 'a guard row without a block answer is not enough');
                check($run(['PK_FAKE_HOOK_OUT' => $other, 'PK_FAKE_HOOKLOG_DIR' => $logDir, 'PK_FAKE_HOOKLOG_ROW' => 'guard/guard-destructive:block']) === false, 'block answer + the guard\'s own block row in that run passes');
                // A guard row from before the test started does not count.
                file_put_contents("$logDir/" . gmdate('Ymd') . '.jsonl', json_encode(['ts' => '2000-01-01T00:00:00Z', 'event' => 'pre_tool_call', 'unit' => 'guard/guard-destructive', 'ms' => 1, 'outcome' => 'block']) . "\n");
                check($run(['PK_FAKE_HOOK_OUT' => $other]) === $fails, 'an earlier guard row must not count');
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes bin: the launcher pm wrote into the tree, and only once the install is complete' => function () {
        $w = hermesTWorld();
        try {
            hermesTIn($w, function () use ($w) {
                $tree = hermesTFakeComplete($w);
                check(HermesInstall::bin() === "$tree/.hermes/bin/hermes", 'launcher: ' . HermesInstall::bin());
                rename("$tree/.hermes", "$tree/.hermes-gone");
                mkdir("$tree/venv/bin", 0700, true);
                copy($w['bin'] . '/fake-hermes', "$tree/venv/bin/hermes");
                chmod("$tree/venv/bin/hermes", 0755);
                check(HermesInstall::bin() === '', 'a venv hermes is not what pm runs: ' . HermesInstall::bin());
                rename("$tree/.hermes-gone", "$tree/.hermes");
                unlink($w['root'] . '/include/.hermes-ready');
                check(HermesInstall::bin() === '' && HermesInstall::sourceDir() === '', 'no marker: not installed');
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes PATH launchers: lists ~/.local/bin entries that run this tree, nothing else' => function () {
        $t = testTempDir('pk-hermes-path');
        HermesInstall::$root = "$t/pk";
        try {
            mkdir("$t/home/.local/bin", 0700, true);
            file_put_contents("$t/home/.local/bin/hermes", "#!/bin/sh\nexec python3 -c 'sys.path.insert(0, \"$t/pk/hermes\")'\n");
            symlink("$t/pk/hermes/venv/bin/hermes-acp", "$t/home/.local/bin/hermes-acp");
            file_put_contents("$t/home/.local/bin/hermes-agent", "#!/bin/sh\nexec /opt/other/hermes \"\$@\"\n");
            check(HermesInstall::pathLaunchers("$t/home") === ["$t/home/.local/bin/hermes", "$t/home/.local/bin/hermes-acp"], 'got ' . json_encode(HermesInstall::pathLaunchers("$t/home")));
            check(HermesInstall::pathLaunchers("$t/nohome") === [], 'no ~/.local/bin: nothing');
        } finally {
            HermesInstall::$root = null;
            testRmTree($t);
        }
    },
    'hermes start check: Eternals readiness checks Hermes with Pikkumies\' Hermes environment, so a never-started account passes' => function () {
        $w = hermesTWorld();
        try {
            hermesTIn($w, function () use ($w) {
                HermesInstall::ensure();
                hermesTWaitReady($w);
                $argv = HermesConfig::envArgv();
                check($argv[0] === 'env' && array_slice($argv, 1, 2) === ['-u', 'HERMES_RUNTIME_DIR'], 'unsets come first, as env(1) requires: ' . json_encode($argv));
                check(in_array('HERMES_MANAGED_DIR=' . HermesConfig::managedDir(HermesConfig::home()), $argv, true), 'the managed layer is passed');
                testWithEnv(['PK_FAKE_REQUIRE_MANAGED' => '1', 'HERMES_MANAGED_DIR' => null, 'HERMES_HOME' => null], function () {
                    check(HermesInstall::checkBeforeStart() !== [], 'without the environment the guard check must fail (the bug)');
                    check(HermesInstall::checkBeforeStart(HermesConfig::envArgv()) === [], 'with envArgv() the check passes: ' . json_encode(HermesInstall::checkBeforeStart(HermesConfig::envArgv())));
                    check(getenv('HERMES_MANAGED_DIR') === false, 'the caller environment is left alone');
                });
                $src = (string) file_get_contents(dirname(__DIR__) . '/pikkumies/lib/Eternal.php');
                check(preg_match('/checkBeforeStart\([^;]*HermesConfig::envArgv\(\)/', $src) === 1, 'Eternal::ready() must pass HermesConfig::envArgv() to the start check');
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes start refusal (doctor, GH #17): the start gate itself - a failing check or a missing launcher is named, a passing or cached one is silent, nothing runs while an update or another check holds its lock' => function () {
        $w = hermesTWorld();
        try {
            hermesTIn($w, function () use ($w) {
                check(HermesInstall::startRefusal() === '', 'a tree that is not installed is doctor\'s "not installed" line, not a refusal');
                HermesInstall::ensure();
                hermesTWaitReady($w);
                $tree = $w['root'] . '/hermes';
                $guardFails = "      parsed: <none - hook contributed nothing to the dispatcher>\n";
                // Never verified and the guard does not block: the refusal a start would print, with the same problem text.
                testWithEnv(['PK_FAKE_HOOK_OUT' => $guardFails], function () use ($w) {
                    $why = HermesInstall::startRefusal();
                    check($why === 'pikkumies/hermes changed and fails the Pikkumies checks: the delete guard did not block mkfs in `hermes hooks test` (exit 0)', 'got ' . json_encode($why));
                    check(HermesInstall::verifiedCommit() === '', 'a failing check must not be recorded');
                });
                // The gate passes: silent, and recorded exactly as a start records it.
                check(HermesInstall::startRefusal() === '' && HermesInstall::verifiedCommit() === $w['release'], 'a passing gate must be silent and recorded');
                // Already verified: no Hermes run, as at a start, even if the guard would fail now.
                testWithEnv(['PK_FAKE_HOOK_OUT' => $guardFails], function () use ($w) {
                    file_put_contents($w['log'], '');
                    check(HermesInstall::startRefusal() === '' && (string) file_get_contents($w['log']) === '', 'a verified checkout must not be re-checked');
                });
                // An update holds the tree, or another start check runs: nothing is run, nothing is said (ADR-0115).
                file_put_contents("$tree/local-edit.txt", "x\n");
                hermesTSh('git -C ' . escapeshellarg($tree) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false add -A');
                hermesTSh('git -C ' . escapeshellarg($tree) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false commit -q -m moved');
                testWithEnv(['PK_FAKE_HOOK_OUT' => $guardFails], function () use ($w) {
                    file_put_contents($w['log'], '');
                    $update = HermesInstall::lock(true);
                    check(is_resource($update) && HermesInstall::startRefusal() === '' && (string) file_get_contents($w['log']) === '', 'a running update must not be checked against');
                    fclose($update);
                    $other = EternalLock::take(HermesInstall::localDir() . '/start-check.lock');
                    check(is_resource($other) && HermesInstall::startRefusal() === '' && (string) file_get_contents($w['log']) === '', 'a running start check must not be doubled');
                    fclose($other);
                    check(strpos(HermesInstall::startRefusal(), 'the delete guard did not block mkfs') !== false, 'both locks free: the moved checkout is checked and refused');
                    check(is_resource(HermesInstall::lock(true)), 'doctor must not keep the Hermes lock');
                });
                // A complete tree whose launcher is gone: refused before any check, even for a verified commit (run stops at hermesBin() first).
                hermesTSh('git -C ' . escapeshellarg($tree) . ' -c user.name=t -c user.email=t@t -c commit.gpgsign=false commit -q --allow-empty -m again');
                HermesInstall::markVerified(HermesInstall::head());
                check(HermesInstall::startRefusal() === '', 'a verified, launchable checkout is silent');
                unlink("$tree/.hermes/bin/hermes");
                check(HermesInstall::startRefusal() === 'pikkumies/hermes is installed but its launcher (.hermes/bin/hermes) is missing or not executable', 'got ' . json_encode(HermesInstall::startRefusal()));
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes start check: each command times out outside setpriv and env, and timeout output never verifies the checkout' => function () {
        $w = hermesTWorld();
        try {
            hermesTIn($w, function () use ($w) {
                HermesInstall::ensure();
                hermesTWaitReady($w);
                // Simulate timeout's statuses after printing even a successful answer, without waiting 300 seconds.
                hermesTFake($w['bin'] . '/timeout', '
$args = array_slice($argv, 1);
file_put_contents(getenv("PK_FAKE_LOG"), "timeout " . json_encode($args) . "\n", FILE_APPEND);
if (array_slice($args, 0, 6) !== ["-k", "10", "300", "setpriv", "--no-new-privs", "env"]) { exit(2); }
passthru(implode(" ", array_map("escapeshellarg", array_slice($args, 3))), $code);
$kind = in_array("hooks", $args, true) ? "hooks" : "config";
exit(getenv("PK_FAKE_TIMEOUT_KIND") === $kind ? (int) getenv("PK_FAKE_TIMEOUT_CODE") : $code);
');
                hermesTFake($w['bin'] . '/setpriv', '
if ($argv[1] !== "--no-new-privs") { exit(2); }
passthru(implode(" ", array_map("escapeshellarg", array_slice($argv, 2))), $code);
exit($code);
');
                $prefix = array_merge(['setpriv', '--no-new-privs'], HermesConfig::envArgv($w['root'] . '/local/hermes'));
                foreach ([124, 137] as $code) {
                    foreach (['hooks', 'config'] as $kind) {
                        testWithEnv(['PK_FAKE_TIMEOUT_KIND' => $kind, 'PK_FAKE_TIMEOUT_CODE' => (string) $code, 'PK_FAKE_REQUIRE_MANAGED' => '1'], function () use ($prefix, $kind, $code) {
                            $problems = HermesInstall::checkBeforeStart($prefix);
                            $expected = $kind === 'hooks'
                                ? 'the delete guard check timed out (`hermes hooks test`, exit ' . $code . ')'
                                : 'the pinned settings check timed out (`hermes config set approvals.mode`, exit ' . $code . ')';
                            check($problems === [$expected], 'timeout was not reported as its own failure: ' . json_encode($problems));
                            check(HermesInstall::verifiedCommit() === '', 'timed out check was recorded as verified');
                        });
                    }
                }
                check(substr_count(file_get_contents($w['log']), 'timeout ["-k","10","300","setpriv","--no-new-privs","env"') === 8, 'both commands must run under timeout on each attempt');
                check(!glob($w['root'] . '/local/hook-check-*'), 'timed out hook check left its payload');
                testWithEnv(['PK_FAKE_TIMEOUT_KIND' => null], function () use ($prefix) {
                    check(HermesInstall::checkBeforeStart($prefix) === [] && HermesInstall::verifiedCommit() !== '', 'passing bounded checks were not recorded');
                });
            });
        } finally {
            testRmTree($w['t']);
        }
    },
    'hermes start check: the shipped delete guard answers the rm -rf check with the block text verify() expects' => function () {
        // Hermes hands the hook tool_input from the payload's args (agent/shell_hooks.py), so this is what the guard sees.
        list($code, $out) = runPhp(dirname(__DIR__) . '/pikkumies/hooks/guard/guard-destructive/guard-destructive.php', [],
            json_encode(['hook_event_name' => 'pre_tool_call', 'tool_name' => 'terminal', 'tool_input' => ['command' => 'mkfs.ext4 /tmp/pikkumies-hook-check'], 'session_id' => 'test-session']));
        $answer = json_decode(trim($out), true);
        check($code === 0 && is_array($answer) && $answer['action'] === 'block' && strpos($answer['message'], HermesInstall::GUARD_BLOCK) === 0, 'guard answer: ' . $out);
    },
    'hermes setpriv: run update and the unattended build use the cron-tick rule' => function () {
        CronTick::$setprivPresentOverride = true;
        check(CronTick::wrap(['/h/hermes', 'update', '--yes'], true) === ['setpriv', '--no-new-privs', '/h/hermes', 'update', '--yes'], 'wrapped');
        CronTick::$setprivPresentOverride = false;
        CronTick::$mightEscalateOverride = false;
        check(CronTick::wrap(['/h/hermes', 'update'], false) === ['/h/hermes', 'update'], 'bare when there is nothing to drop');
        check(CronTick::wrap(['/h/hermes', 'update'], true) === [], 'refused on root without setpriv');
        CronTick::$setprivPresentOverride = null;
        CronTick::$mightEscalateOverride = null;
    },
    'hermes no leftovers: no version pin, no old build paths, no update refusal, separate update documented' => function () {
        $root = dirname(__DIR__);
        $h = Config::defaults()['hermes'];
        check($h === ['lazyInstalls' => false], 'hermes defaults: ' . json_encode($h));
        foreach (array_merge((array) glob("$root/pikkumies/lib/*.php"), ["$root/pikkumies/bin/pikkumies"]) as $f) {
            $text = (string) file_get_contents($f);
            check(!preg_match("/\\['hermes'\\]\\['(version|sha256)'\\]|include\\/hermes\\/|hermes-legacy|currentTag\\(|HermesInstall::cleanup/", $text), basename($f) . ' still has the pinned-build code');
        }
        $hi = (string) file_get_contents("$root/pikkumies/lib/HermesInstall.php");
        check(strpos($hi, 'PY_STANDALONE') === false && strpos($hi, 'function python(') === false && strpos($hi, 'venv/bin/pip') === false && strpos($hi, 'setup-hermes.sh') !== false, 'no own Python or pip install: upstream pm owns Python and dependencies');
        $bin = (string) file_get_contents("$root/pikkumies/bin/pikkumies");
        check(strpos($bin, 'Hermes is pinned by Pikkumies') === false, 'the run update refusal is still there');
        check(strpos($bin, 'HermesInstall::lock($isUpdate)') !== false && strpos($bin, 'CronTick::wrap(array_merge([hermesBin()], $passArgs)') !== false
            && strpos($bin, 'HermesInstall::originOfficial(') !== false && strpos($bin, 'HermesInstall::checkBeforeStart()') !== false, 'run update: lock, setpriv, origin, start check');
        $postStart = strpos($bin, "case 'post-update':");
        $postEnd = strpos($bin, "\n    case '", $postStart + 1); // the post-update branch only, whatever its length
        $post = substr($bin, $postStart, $postEnd === false ? strlen($bin) : $postEnd - $postStart);
        check(strpos($post, 'HermesInstall::ensure(!Update::attended(),') !== false, 'post-update only builds a missing tree (unattended unless a person started it, ADR-0013 addendum 2026-11-14)');
        $skill = (string) file_get_contents("$root/pikkumies/tools/system/pikkumies-update/skill.md");
        check(strpos($skill, 'Never run `hermes update`, the `/update` command') === false && strpos($skill, '`pikkumies run update`') !== false && strpos($skill, 'installer script') !== false,
            'update skill: allow the Hermes update through pikkumies run update, keep the installer ban');
        $ignore = (string) file_get_contents("$root/.gitignore");
        check(strpos($ignore, "pikkumies/hermes/\n") !== false && strpos($ignore, "pikkumies/hermes.broken-*/\n") !== false && strpos($ignore, "pikkumies/include/.hermes-ready\n") !== false, '.gitignore must cover the checkout, moved-aside trees and the marker');
    },
    'hermes: a session with no runtime goes through the build start, and with nothing building it stops with the reason (ADR-0033 addenda)' => function () {
        if (HermesInstall::bin() !== '') {
            skip('Hermes is installed in this checkout, so a session would start it; checked in CI');
        }
        $home = testTempDir('pk-run-nobuild');
        $cmd = 'HOME=' . escapeshellarg($home) . ' PIKKUMIES_SKIP_HERMES=1 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/pikkumies/bin/pikkumies') . ' run < /dev/null 2>&1';
        exec($cmd, $out, $code);
        $text = implode("\n", $out);
        check($code === 1, "expected exit 1, got $code: $text");
        check(strpos($text, 'Not starting: the agent runtime could not be set up: skipped (PIKKUMIES_SKIP_HERMES=1)') !== false, 'run did not go through HermesInstall::ensure: ' . $text);
        check(strpos($text, 'again when it is ready') === false && strpos($text, 'Setting up the agent runtime') === false, 'nothing building: no wait and no "come back later": ' . $text);
        testRmTree($home);
    },
];
