<?php
/**
 * HaltRun: the halt guard's one-shot path (ADR-0047). `pikkumies <free text>` becomes `hermes chat
 * --query=...`, which answers and exits when stdin or stdout is not a terminal (Hermes' own
 * behaviour, ADR-0022); `pre_verify` only fires inside a turn that edited a file (agent/turn_stop_gates.py,
 * Hermes v2026.9.24), so a one-shot run with no file edit never reaches it. This wrapper runs the
 * same HaltJudge itself once the process has exited, from the snapshot hooks/halt/halt-snapshot/
 * wrote at pre_llm_call and the command log (ADR-0044) as evidence, and skips judging whenever the
 * live hook already judged that turn (HaltState::alreadyJudgedThisTurn). Interactive sessions never
 * call this: bin/pikkumies only reaches it for a seeded prompt without a TTY on stdin or stdout.
 * Every Hermes run here carries PIKKUMIES_ONESHOT=1 (HookAsync::ONESHOT_ENV): the interval hook units' records are still
 * kept, but post_llm_call starts no background run, which could never be shown and would take the run a check made at
 * the end of the judged turn needs (ADR-0067).
 * With a StreamProgress renderer (a one-shot question on the prompt path, ADR-0109) the runs are `--format=stream-json`:
 * the renderer prints progress on stderr, each answering run's text goes to stdout (a blank line between), the wrap-up
 * turn's text goes to stderr, and the halt guard's steps are said on stderr. That path also comes here with the halt
 * guard off; then Hermes runs once and nothing is judged.
 */
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/HaltState.php';
require_once __DIR__ . '/HaltJudge.php';
require_once __DIR__ . '/HookAsync.php';
require_once __DIR__ . '/Antipatterns.php';
require_once __DIR__ . '/StreamProgress.php';
require_once __DIR__ . '/GatewayWait.php';
require_once __DIR__ . '/RunBound.php';

class HaltRun
{
    const MAX_CONTINUES = 3;         // mirrors Hermes' own agent.max_verify_nudges default (ADR-0047 verified facts)
    const CAPTURE_MAX = 40000;       // bytes of printed output kept as the judged "final answer"
    /** Printed when Hermes could not be started at all. Not a claimed cause: a process or memory limit fails the same way. */
    const START_FAILED = 'Could not start Hermes. If the prompt is long (over about 128 KB), it does not fit on a command line:'
        . " put it in a file, `pikkumies --prompt-file FILE`, or send it on stdin with `pikkumies --prompt-file -`.\n";

    /**
     * Runs $hermesBin with $passArgs (['chat', '--query=...']), judging and resuming as needed; returns the exit code.
     * $render: a StreamProgress for a prompt-path question (ADR-0109), else null (plain passthrough, judged as before).
     */
    public static function run($hermesBin, array $passArgs, ?StreamProgress $render = null)
    {
        $startedAt = time();
        $lost = false;
        list($code, $output, $sessionId) = self::exec($hermesBin, $passArgs, $render, false, $lost);
        if ($lost) {
            return self::lostTurn($sessionId, $code); // the report is out; a lost turn is never judged or resumed (ADR-0122)
        }
        if ($render !== null && !empty(Config::load()['halt']['disabled'])) {
            return $code; // halt guard off: the question still gets its progress lines, nothing is judged
        }
        if ($sessionId === '') {
            return $code; // no session id in the output (plain text answer): nothing to judge against
        }
        $resumeTail = self::formatArgs($passArgs); // a stream-json caller keeps getting stream-json on the resumes
        $continuesLeft = self::MAX_CONTINUES;
        $budget = RunBound::budgetSeconds(Config::load()); // run.budgetSeconds: past it, no further resume of an unfinished run
        $wrappedUp = false;
        // One resume of the session; true when its turn was lost (the report is out and the run ends, see lostTurn()).
        $resume = function ($text, $aside) use ($hermesBin, $sessionId, $resumeTail, $render, &$code, &$output) {
            $lost = false;
            list($code, $output) = self::exec($hermesBin, array_merge(['chat', '--resume=' . $sessionId, '--query=' . HaltJudge::note($text)], $resumeTail), $render, $aside, $lost);
            return $lost;
        };
        while (true) {
            if (HaltState::alreadyJudgedThisTurn($sessionId)) {
                return $code; // the live pre_verify hook already judged this turn
            }
            $state = HaltState::load($sessionId);
            if ($state === null) {
                return $code; // no snapshot for this session: pre_llm_call never ran
            }
            $evidence = ['commands' => HaltState::commandsSince(Config::localDir() . '/logs/commands', $sessionId, (int) $state['turn_started']), 'changedPaths' => []];
            $verdict = HaltJudge::evaluate((string) $state['user_message'], (string) $state['tail'], $evidence, $output);
            // Antipatterns (ADR-0088): a continue/wrap-up message gets the matching lines appended (no extra turn);
            // a verdict with no message of its own gets the run's one wrap-up slot instead ($wrappedUp below).
            $applied = Antipatterns::apply($verdict, Antipatterns::forTurn($sessionId, $output, $evidence['commands'], 'oneshot'));
            $verdict['message'] = $applied['message'];
            HaltState::logDecision($sessionId, 'oneshot', 0, $verdict, 0, $continuesLeft === 0); // no continue left after this one (ADR-0102)
            if ($verdict['verdict'] === 'continue' && $continuesLeft > 0 && $budget > 0 && time() - $startedAt >= $budget) {
                // The one-shot has used its time (ADR-0126): another resume would start a new Hermes run with a new budget of its own.
                $stop = 'Stopped: this run used its time limit of ' . (int) floor($budget / 60) . ' minutes (run.budgetSeconds) and is not finished. What is above is what it got to.';
                if ($render !== null) {
                    $render->say($stop);
                } else {
                    fwrite(STDERR, 'Pikkumies: ' . $stop . "\n");
                }
                return $code;
            }
            if ($verdict['verdict'] === 'continue' && $continuesLeft > 0) {
                $continuesLeft--;
                if ($render !== null) {
                    $render->say('Not finished, continuing (' . (self::MAX_CONTINUES - $continuesLeft) . ' of ' . self::MAX_CONTINUES . ')');
                }
                // after the wrap-up turn, a further continue is still wrap-up talk, not an answer: stderr (ADR-0109)
                if ($resume($verdict['message'], $wrappedUp)) {
                    return self::lostTurn($sessionId, $code);
                }
                continue;
            }
            if ($verdict['verdict'] === 'done-wrapup' && !$wrappedUp) {
                $wrappedUp = true;
                if (self::detachWrapUp($hermesBin, array_merge(['chat', '--resume=' . $sessionId, '--query=' . HaltJudge::note($verdict['message'])], $resumeTail), $sessionId)) {
                    return $code; // unattended: the answer is out; the wrap-up runs on its own (ADR-0103)
                }
                if ($render !== null) {
                    $render->say('Wrapping up');
                }
                if ($resume($verdict['message'], true)) {
                    return self::lostTurn($sessionId, $code);
                }
                continue; // the wrap-up turn may itself edit a file and get judged live; check again before acting further
            }
            if ($applied['resume'] !== null && !$wrappedUp) {
                $wrappedUp = true;
                if (self::detachWrapUp($hermesBin, array_merge(['chat', '--resume=' . $sessionId, '--query=' . HaltJudge::note($applied['resume'])], $resumeTail), $sessionId)) {
                    return $code;
                }
                if ($render !== null) {
                    $render->say('Wrapping up');
                }
                if ($resume($applied['resume'], true)) {
                    return self::lostTurn($sessionId, $code);
                }
                continue; // same single wrap-up slot as done-wrapup above: ADR-0047's bound stays 3 continues + 1 final resume
            }
            return $code;
        }
    }

    /** Records that a run ended in a lost turn (so the stage that counts skipped judge resumes can find it) and returns the exit code. */
    private static function lostTurn($sessionId, $code)
    {
        if ($sessionId !== '' && empty(Config::load()['halt']['disabled'])) { // with the guard off nothing is judged, so no skipped judge to record
            HaltState::logDecision($sessionId, 'oneshot', 0, ['verdict' => 'lost-turn']);
        }
        return $code;
    }

    const WRAPUP_DETACH_ENV = 'PIKKUMIES_WRAPUP_DETACH'; // set to 1 by an unattended caller (a support job) that reads the answer and goes
    const WRAPUP_DETACH_SECONDS = 300;                  // the detached wrap-up's own bound: no caller watches it

    /**
     * With PIKKUMIES_WRAPUP_DETACH=1, the run's one wrap-up turn (save a lesson, one idea: HaltJudge::WRAPUP) starts in its
     * own session under `timeout`, its output to a 0600 log, and the run returns at once: the caller has the answer
     * without waiting for the memory save (ADR-0103). Nothing is skipped: the same resume runs, with the same bound of 3
     * continues + 1 wrap-up. Returns false (the caller runs it inline, as without the variable) when the variable is not
     * set, setsid or timeout is missing, or the start fails.
     */
    public static function detachWrapUp($hermesBin, array $argv, $sessionId)
    {
        if (getenv(self::WRAPUP_DETACH_ENV) !== '1') {
            return false;
        }
        $setsid = trim((string) @shell_exec('command -v setsid 2>/dev/null'));
        $timeout = trim((string) @shell_exec('command -v timeout 2>/dev/null'));
        $dir = Config::localDir() . '/logs/halt-guard';
        if ($setsid === '' || $timeout === '' || (!is_dir($dir) && !@mkdir($dir, 0700, true))) {
            return false;
        }
        $log = $dir . '/wrapup-' . sha1((string) $sessionId) . '.log';
        $cmd = escapeshellarg($setsid) . ' ' . escapeshellarg($timeout) . ' -k 10 ' . self::WRAPUP_DETACH_SECONDS . ' ' . escapeshellarg($hermesBin);
        foreach ($argv as $a) {
            $cmd .= ' ' . escapeshellarg($a);
        }
        $env = getenv();
        $env[HookAsync::ONESHOT_ENV] = '1';
        unset($env[self::WRAPUP_DETACH_ENV]);
        $old = umask(0077);
        $p = @proc_open($cmd . ' &', [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, $env);
        umask($old);
        if (!is_resource($p) || proc_close($p) !== 0) {
            return false;
        }
        HaltState::logDecision($sessionId, 'oneshot', 0, ['verdict' => 'wrapup-detached']);
        return true;
    }

    /**
     * execOnce(), run again while Hermes ends it with "Gateway starting: deadline" having done nothing (GH #12, ADR-0113):
     * its client gives a cold gateway a fixed 60 s, and a re-run attaches to the gateway already starting. Between runs
     * GatewayWait waits for that gateway to answer; when it is gone instead, the held error is said and the run ends as
     * it did before. The stream-json render path sees the error, and so does a caller's own `--format stream-json` with
     * no renderer (`run chat`, the support job's form): there a parse-only StreamProgress reads the stream, stdout is held
     * only while every line is a `system` or `result` event, and a held run's stream is dropped for the re-run, or
     * written unchanged with one stderr line when it is said. A plain-text passthrough is unchanged. A question read
     * from stdin (`--query-file -`, how a support job asks) is first kept in a private file (keepStdin), so the re-run
     * hands Hermes the same question; the file is removed when the run ends. "Gateway connection failed; no local fallback"
     * with nothing done (GH #12 finding 4) is run again once, whether or not a gateway answers: every re-run seen of it was a
     * single one, so a second failure in a row is said with its cause instead of repeating on a loaded host.
     * A run that ends with "Gateway disconnected; turn outcome is unknown" (a lost turn, GH #19, ADR-0122) is never held or run again: it did work.
     * $lost is set true for it, after the report is said, so run() ends without judging or resuming.
     */
    private static function exec($hermesBin, array $argv, ?StreamProgress $render = null, $aside = false, &$lost = null)
    {
        $lost = false;
        $home = (string) getenv('HERMES_HOME');
        // A caller's own `--format stream-json` (`run chat`, how a support job asks) has no renderer: a parse-only one reads
        // the stream, and its stdout is held only while the run has said nothing yet (execOnce, quietStart).
        $raw = $render === null && $home !== '' && self::formatArgs($argv) === ['--format=stream-json'];
        $probe = $raw ? new StreamProgress(false, false, null, fopen('php://memory', 'w+')) : $render;
        $say = function ($line) use ($render) {
            if ($render !== null) {
                $render->say($line);
            } else {
                fwrite(STDERR, 'Pikkumies: ' . $line . "\n");
            }
        };
        $kept = null;
        if ($probe !== null && $home !== '' && self::readsStdin($argv)) {
            $kept = self::keepStdin($argv);
            if ($kept === false) {
                $say('Could not keep the question in ' . Config::shown(Config::localDir() . '/state/oneshot') . ' (is the disk full?)');
                return [1, '', ''];
            }
            if ($kept !== null) {
                $argv = $kept[0];
            }
        }
        $hold = $probe !== null && $home !== '' && !self::readsStdin($argv) ? ['GatewayWait', 'triggered'] : null;
        $connectRerun = false;
        try {
            while (true) {
                $mark = GatewayWait::logMark($home);
                $result = self::execOnce($hermesBin, $argv, $render, $aside, $hold, $raw ? $probe : null);
                if ($hold === null || $probe->heldError() === '') {
                    if ($probe !== null && GatewayWait::lostTurn($probe->lastError())) {
                        $lost = true;
                        self::sayLostTurn($render, $home, $probe->sessionId(), $mark);
                    }
                    return $result;
                }
                $release = function ($why) use ($render, $probe, $result) {
                    if ($render !== null) {
                        $render->releaseError($why);
                        return;
                    }
                    fwrite(STDOUT, $result[3]); // the held run's own stream, unchanged: the caller reads its result event as before
                    fwrite(STDERR, 'Pikkumies: Hermes: ' . $probe->heldError() . ' (' . $why . ")\n");
                };
                $connect = trim($probe->heldError()) === GatewayWait::CONNECT;
                if ($connect && $connectRerun) {
                    $release('the agent gateway did not take the connection twice in a row, so the question did not run');
                    return $result;
                }
                if (GatewayWait::run($home, $say) !== 'ready' && !$connect) {
                    $release('the agent gateway stopped before it finished starting, so the question did not run');
                    return $result;
                }
                if ($connect) {
                    $connectRerun = true;
                    $say('The agent gateway did not take the connection; asking again');
                }
            }
        } finally {
            if (is_array($kept)) {
                @unlink($kept[1]);
            }
        }
    }

    /** Says what is known after a lost turn (GatewayWait::lostReport) on stderr; always, like any error (ADR-0109). */
    private static function sayLostTurn(?StreamProgress $render, $home, $sessionId, array $mark)
    {
        foreach (GatewayWait::lostReport($home, $sessionId, $mark) as $line) {
            if ($render !== null) {
                $render->warn($line);
            } else {
                fwrite(STDERR, 'Pikkumies: ' . $line . "\n");
            }
        }
    }

    /**
     * Copies the stdin question into a new 0600 file in local/state/oneshot (dir 0700) and returns [$argv with the stdin
     * form replaced by --query-file=<that file>, the file]. Null when stdin is empty (Hermes then reports the empty
     * question itself, as before) or the directory cannot be made (stdin is untouched and read by Hermes as before);
     * false when stdin was read but could not be written in full. Files left by a killed run are removed after a day.
     */
    private static function keepStdin(array $argv)
    {
        $dir = Config::localDir() . '/state/oneshot';
        if ((!is_dir($dir) && !@mkdir($dir, 0700, true)) || is_link($dir)) {
            return null;
        }
        foreach ((array) glob($dir . '/question-*') as $old) {
            if (is_file($old) && !is_link($old) && @filemtime($old) < time() - 86400) {
                @unlink($old);
            }
        }
        $old = umask(0077);
        $file = @tempnam($dir, 'question-');
        umask($old);
        if ($file === false || dirname($file) !== $dir) {
            if (is_string($file)) {
                @unlink($file);
            }
            return null;
        }
        $fh = @fopen($file, 'wb');
        $copied = is_resource($fh) ? stream_copy_to_stream(STDIN, $fh) : false;
        $closed = is_resource($fh) && fclose($fh);
        clearstatcache(true, $file);
        if ($copied === false || !$closed || filesize($file) !== $copied) {
            @unlink($file);
            return false;
        }
        if ($copied === 0) {
            @unlink($file);
            return null;
        }
        $out = [];
        for ($i = 0, $n = count($argv); $i < $n; $i++) {
            if ($argv[$i] === '--query-file=-') {
                $out[] = '--query-file=' . $file;
            } elseif ($argv[$i] === '--query-file' && ($argv[$i + 1] ?? null) === '-') {
                $out[] = '--query-file=' . $file;
                $i++;
            } else {
                $out[] = $argv[$i];
            }
        }
        return [$out, $file];
    }

    /** Whether the question is read from stdin: `--query-file=-` or `--query-file -` (Hermes reads it itself). */
    private static function readsStdin(array $argv)
    {
        $i = array_search('--query-file=-', $argv, true);
        $j = array_search('--query-file', $argv, true);
        return $i !== false || ($j !== false && isset($argv[$j + 1]) && $argv[$j + 1] === '-');
    }

    /**
     * One Hermes run: streams stdout to the user as it arrives (unchanged from today) while also
     * keeping the last CAPTURE_MAX bytes of it. The arguments go to Hermes unchanged: Hermes'
     * --usage-file is a top-level, one-shot-only flag, and after `chat` it is an unrecognised argument
     * that stops the run (Hermes v0.22.2 hermes_cli/_parser.py). The session id comes from the
     * stream-json `init`/`result` event when the caller asked for `--format=stream-json`.
     * Returns [exit code, captured output, session id ('' when none was printed or it is not valid)]. With $render the
     * stream goes to it instead of stdout; the run's answer text is printed (to stderr for a wrap-up turn, $aside) and
     * returned as the captured output, and the session id comes from the renderer.
     */
    private static function execOnce($hermesBin, array $argv, ?StreamProgress $render = null, $aside = false, ?callable $hold = null, ?StreamProgress $probe = null)
    {
        $cmd = 'exec ' . escapeshellarg($hermesBin);
        foreach ($argv as $a) {
            $cmd .= ' ' . escapeshellarg($a);
        }
        $env = getenv();
        $env[HookAsync::ONESHOT_ENV] = '1';
        $p = @proc_open($cmd, [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR], $pipes, null, $env);
        $output = '';
        $raw = 0;
        $code = 1;
        $pending = ''; // with $probe: stdout held back while the run has said nothing yet
        $live = $probe === null;
        $started = is_resource($p);
        if ($started) {
            while (!feof($pipes[1])) {
                $chunk = fread($pipes[1], 65536);
                if ($chunk === false || $chunk === '') {
                    if (feof($pipes[1])) {
                        break;
                    }
                    continue;
                }
                $raw += strlen($chunk);
                if ($render !== null) {
                    $render->feed($chunk);
                    continue;
                }
                if ($probe !== null) {
                    $probe->feed($chunk); // always: a run that did work still ends in a result event, which says whether the turn was lost
                }
                if (!$live) {
                    $pending .= $chunk;
                    if (strlen($pending) <= self::CAPTURE_MAX && self::quietStart($pending)) {
                        continue;
                    }
                    $chunk = $pending; // the run started working: out with what was held, then live as before
                    $pending = '';
                    $live = true;
                }
                fwrite(STDOUT, $chunk);
                $output .= $chunk;
                if (strlen($output) > self::CAPTURE_MAX * 2) {
                    $output = substr($output, -self::CAPTURE_MAX); // bound memory while a long answer is still streaming
                }
            }
            fclose($pipes[1]);
            $code = proc_close($p);
        }
        // Not started: proc_open fails (PHP 8.3+, posix_spawn), or the forked child cannot exec sh and exits 127 silently (older PHP).
        if (!$started || ($code === 127 && $raw === 0)) {
            fwrite(STDERR, self::START_FAILED);
            return [$code, '', $render !== null ? $render->sessionId() : ''];
        }
        if ($render !== null) {
            $answer = $render->finishRun($code, $hold);
            if ($answer !== '') {
                // Model-written text reaching a terminal is cleaned of control characters, line breaks kept (ADR-0109): the
                // wrap-up always goes to stderr, the answer when stdout is a terminal; a pipe or file gets the answer as written.
                $toTerminal = $aside || (function_exists('stream_isatty') && @stream_isatty(STDOUT));
                $shown = $toTerminal ? Cli::cleanString(rtrim($answer, "\n")) : rtrim($answer, "\n");
                fwrite($aside ? STDERR : STDOUT, ($aside ? '' : $render->answerSeparator()) . $shown . "\n");
            }
            return [$code, strlen($answer) > self::CAPTURE_MAX ? substr($answer, -self::CAPTURE_MAX) : $answer, $render->sessionId()];
        }
        if ($probe !== null) {
            // Only a run whose stdout was all held can be held as a whole: anything already written is with the caller.
            $probe->finishRun($code, $live ? null : $hold);
            if (!$live && $probe->heldError() !== '') {
                $held = strlen($pending) > self::CAPTURE_MAX ? substr($pending, -self::CAPTURE_MAX) : $pending;
                return [$code, $held, self::streamSessionId($held), $pending];
            }
            fwrite(STDOUT, $pending);
            $output .= $pending;
        }
        $output = strlen($output) > self::CAPTURE_MAX ? substr($output, -self::CAPTURE_MAX) : $output;
        return [$code, $output, self::streamSessionId($output)];
    }

    /** Whether every complete line so far is a `system` event or the `result` event: the run has not started any work. */
    private static function quietStart($pending)
    {
        $lines = explode("\n", (string) $pending);
        array_pop($lines); // the line still being written
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $e = json_decode($line, true);
            if (!is_array($e) || !isset($e['type']) || !in_array($e['type'], ['system', 'result'], true)) {
                return false;
            }
        }
        return true;
    }

    /** `hermes chat` options that take the next word as their value (Hermes v0.22.2 hermes_cli/_parser.py): that word is never read as an option. */
    const VALUE_OPTIONS = ['-q', '--query', '--query-file', '-m', '--model', '-t', '--toolsets', '--reasoning', '-s', '--skills',
        '--provider', '-r', '--resume', '--in', '--image', '--max-turns', '--run-budget', '--source'];

    /**
     * The caller's format for the resumes, as ['--format=<value>'], or [] when none was given. Read the way Hermes'
     * argparse reads it: `--format x`, `--format=x`, or an abbreviation down to `--f` (no other chat option starts
     * with f); the word after an option that takes a value is skipped, never read as the format. A call argparse would
     * reject (`-q --format`, which it reads as a missing query) never prints a session id, so it is never resumed.
     */
    public static function formatArgs(array $passArgs)
    {
        $format = [];
        for ($i = 0, $n = count($passArgs); $i < $n; $i++) {
            $a = (string) $passArgs[$i];
            if (preg_match('/^--f(o(r(m(at?)?)?)?)?(=(.*))?$/s', $a, $m)) {
                if (isset($m[5]) && $m[5] !== '') { // the =value form
                    $format = ['--format=' . $m[6]];
                } elseif ($i + 1 < $n) {
                    $format = ['--format=' . $passArgs[++$i]];
                }
            } elseif (in_array($a, self::VALUE_OPTIONS, true)) {
                $i++; // its value, whatever it looks like
            }
        }
        return $format; // the last one wins, as in argparse
    }

    /** The session id from the last stream-json event that carries one; '' for plain text output. */
    public static function streamSessionId($output)
    {
        $lines = preg_split('/\r?\n/', (string) $output);
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $line = trim($lines[$i]);
            if ($line === '' || $line[0] !== '{') {
                continue;
            }
            $event = json_decode($line, true);
            if (is_array($event) && isset($event['session_id']) && is_string($event['session_id'])
                && preg_match('/^[A-Za-z0-9._-]{1,128}$/', $event['session_id'])) {
                return $event['session_id'];
            }
        }
        return '';
    }
}
