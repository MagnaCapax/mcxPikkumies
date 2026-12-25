# ADR-0033: Vanilla Hermes as a git checkout in pikkumies/hermes, updated separately

## Metadata
- Author: Aleksi Ursin / MCX (with Väinämöinen)
- Date: 2026-10-16
- Status: Accepted. Supersedes [ADR-0009](0009-hermes-from-a-pinned-release-tarball.md) (pinned, checksum-verified release tarball).

## Context
The operator's request of 2026-10-16: "make sure we use vanilla hermes, which can be updated at all will and seaprately, places in pikkumies/hermes ... and make sure no shit to clean is left over from this if changes needed".

ADR-0009 built a stripped tarball of one pinned tag (no `tests/`, `website/`, `apps/`, no `.git`) into `include/hermes-<tag>/`, so `hermes update` refused and only a Pikkumies commit could move Hermes. That is the opposite of each part of the request: the tree was not vanilla, Hermes could not be updated at will, its version was tied to Pikkumies, and it lived elsewhere.

Facts this rests on, read in upstream source (shallow checkout at `e5eb6b36fe`, 2026-10-16) and checked in a throwaway HOME:
- `hermes update` needs a git checkout with an `origin` remote.
- From v0.22 a venv plus `pip install -e .` no longer works: every core dependency in `pyproject.toml` is gated `; python_version >= '3.14'` (46 lines; `requires-python = ">=3.11,<3.15"`), so on Python 3.13 pip installs the package with no dependencies and `hermes` dies on its first import (found in the first live check of this ADR, 2026-10-16). Upstream's supported bootstrap is its package manager: `scripts/install.sh` (`ensure_uv`, `bootstrap_python`, `bootstrap_pm`) and `setup-hermes.sh` stage the uv pinned in `pm/lock.json` (sha256-checked) into the store slot `<store>/uv-<version>-<target>/`, let that uv install a bootstrap Python of the pinned minor version, and run `<python> -m pm.cli install` in the checkout. pm then installs its own Python and the tools into the store, commits the dependency environment under `HERMES_HOME/installs/`, and writes the checkout's launcher `.hermes/bin/hermes` (`hermes_cli/venv_sync.py` `publish_launchers`).
- pm's store is `HERMES_RUNTIME_DIR` when set, else `HERMES_HOME/tools` when `HERMES_HOME` is outside `~/.hermes` (`pm/environments.py` `store_root`, `hermes_constants.py` `get_default_hermes_root`); its uv cache is `HERMES_HOME/cache/uv` (`pm/packages.py` `uv_cache_dir`). So one `HERMES_HOME` gives install, runtime and `hermes update` the same store.
- Both upstream scripts also publish launchers into `~/.local/bin` and append a PATH line to `~/.bashrc`, `~/.zshrc` or `~/.bash_profile` (`setup-hermes.sh:210-262`; `install.sh` `wire_shell_path`), and `install.sh` tries sudo for system packages, so neither is run. `setup-hermes.sh` is the developer setup: its default `--test-environment` prepares the test environment, and its own comment says installers call `pm.cli install` without it.
- For a checkout of the official repository the updater follows the **stable** channel by default (`hermes_cli/update_channel.py` `default_channel`, `_tracks_official_origin`) and only moves forward. A stable release is a tag matching `STABLE_TAG_RE` = `vX.Y.Z` with a major of at most three digits. The old date tags (`v2026.9.24`) do not match, and a plain version sort ranks `v2026.9.24` above `v0.22.2`, so the tag has to be chosen with upstream's own rule.
- A Python environment moved or renamed after it is built breaks: script shebangs and `pyvenv.cfg` keep the old absolute path, and pm's launchers name the checkout's absolute path. The tree is set up where it stays.
- The updater stashes untracked files in the checkout (`update_cmd_stash.py`), so markers and locks belong outside it.
- Its "another instance is running" check is Windows-only (`hermes_cli/update_cmd.py` `_is_windows()`, read in v2026.9.24); on Linux it updates under running sessions.
- An update may install `libatomic1` with sudo or as root (`pm/libatomic.py`, run from `pm/client.py`), with no prompt when there is no TTY.
- An update writes `hermes`, `hermes-acp` and `hermes-agent` launchers into `~/.local/bin` unless `cli.expose_on_path` is false (`hermes_cli/_launchers.py` `expose_cli`). A bare `hermes` there would run with Hermes' own defaults in `~/.hermes`, without the Pikkumies config (approvals, hooks, logins), and leaves files outside `pikkumies/`.
- After an update the in-tree launcher is `<checkout>/.hermes/bin/hermes`, written by `hermes_cli/venv_sync.py` (confirmed in the throwaway HOME).
- `security.allow_lazy_installs: false` ([ADR-0021](0021-web-access-off-unless-configured.md)) only gates the optional tools (agent-browser, chromium, cua-driver). The tools an update always installs (`pm/client.py` `ensure_tools_for_sync`) were measured in the throwaway HOME: ripgrep 6 MB, npm 17 MB, uv 54 MB, node 223 MB, Python 3.14 395 MB, ffmpeg 438 MB (about 1.13 GB), plus the committed dependency environment of 385 MB, all under `HERMES_HOME` (`local/hermes/tools`, `local/hermes/installs`).

## Options Considered
- **Keep the pinned tarball (ADR-0009).** Reviewed, checksum-verified builds; contradicts the request.
- **Run the upstream installer.** Vanilla in the upstream sense, but edits shell files and tries sudo.
- **Clone `main`.** Unreleased code; the updater would then wait for the next release anyway.
- **Clone the newest stable release tag, venv and editable install inside it.** Tried first; fails from v0.22 (dependencies gated on Python 3.14, above).
- **Run `setup-hermes.sh` or `install.sh` as they are.** Upstream's own bootstrap, but both edit shell files and publish `~/.local/bin` launchers; `install.sh` tries sudo.
- **Clone the newest stable release tag and run the bootstrap steps of those scripts, without the launcher, shell-file and sudo steps; let Hermes' own updater move it.** Chosen.
- **A separate `pikkumies hermes-update` verb.** Not needed: `pikkumies run update` already sets `HERMES_HOME` and passes the arguments to Hermes.

## Decision
- **Install.** `HermesInstall::ensure()` lists the tags of `https://github.com/NousResearch/hermes-agent.git` and picks the newest one matching upstream's `STABLE_TAG_RE`. In the background (`HermesInstall::build()` in a fresh PHP process, under `include/.hermes-build.lock`, log `local/install.log`, inside `setpriv --no-new-privs` when it exists) it runs `git clone --depth 1 --branch <tag>` into `pikkumies/hermes`, then upstream's bootstrap the way `install.sh` and `setup-hermes.sh` do it: the uv pinned in the checkout's `pm/lock.json` for this machine is downloaded (upstream's mirror only on a network failure, as upstream), its sha256 checked before unpacking, and staged into `local/hermes/tools/uv-<version>-<target>/`; `uv python install --no-bin --no-registry <minor>` and `uv python find --managed-python <minor>` give the bootstrap Python; `<python> -m pm.cli install` runs in the checkout. Then `include/.hermes-ready` is written. Every step runs with `HERMES_HOME=local/hermes`, `UV_NO_CONFIG=1` (as upstream) and `HERMES_RUNTIME_DIR` removed, so the store is `local/hermes/tools` now and for every later run and update. Two additions keep uv's own files inside `pikkumies/`: `UV_PYTHON_INSTALL_DIR=local/hermes/bootstrap-python` (else `~/.local/share/uv/python`) and `UV_CACHE_DIR=local/hermes/cache/uv` (pm's own uv cache). Unless `hermes.lazyInstalls` is on, pm gets `--without agent-browser --without cua-driver`, upstream's `install.sh --skip-browser --skip-computer-use`; pm records the choice, so `hermes update` keeps those tools out too (`pm/defaults.py`). Nothing in the tree is changed or removed, and no system Python is needed: [ADR-0014](0014-standalone-python-when-the-system-one-is-too-old.md)'s standalone Python is no longer used.
- **Complete** means `pikkumies/hermes/.git` exists and `include/.hermes-ready` exists. The hermes command is the launcher pm writes, `pikkumies/hermes/.hermes/bin/hermes`; it runs pm's committed environment.
- **No tree is ever deleted.** An incomplete tree (a failed or interrupted build) is moved aside to `pikkumies/hermes.broken-<UTC time>` by `pikkumies install` and reported; it can hold the user's own stashed changes. `post-update` (the daily cron) builds only where no tree exists at all, and not on a root-capable host without setpriv ([ADR-0025](0025-scheduled-jobs-per-minute-tick-under-no-new-privs.md)).
- **Separate updates.** `pikkumies update` and its daily cron never update Hermes. Hermes updates only when the user asks: `/update` in a session, or `pikkumies run update [args]`. The latter runs the updater under `setpriv --no-new-privs` (refused on a root-capable host without setpriv, the `CronTick::wrap` rule), refuses an origin that is not the official repository, and needs the Hermes lock alone.
- **The Hermes lock** (`local/hermes.lock`): every `pikkumies run` session and every cron tick holds it shared for as long as Hermes runs; `pikkumies run update` takes it exclusive without waiting and refuses while any session or job runs. This replaces the `/proc` scan of ADR-0009.
- **Checks before every start.** `local/hermes-verified.json` records the last commit that passed. When the checked-out commit differs (an update from either path, a hand edit), `run` and `cron-tick` first check that every config key `HermesConfig` writes is still in the installed source (`HermesInstall::CONFIG_FACTS`), and that `hermes hooks test pre_tool_call --for-tool terminal` with an `rm -rf` payload is blocked by the Pikkumies delete guard. A failure stops the start with the reason; a pass is recorded. `pikkumies run update` runs the same checks right after updating. This also covers `/update` inside a session, which bypasses `pikkumies run update`.
- **Generated config.** `cli.expose_on_path: false` (no launchers in `~/.local/bin`); `updates.check: false` stays (a check at session start is a call to GitHub the user did not ask for, AGENTS.md); `security.allow_lazy_installs: false` stays (ADR-0021).
- **Doctor** shows the tag or branch, short commit, `vanilla` or `local changes` (`git status --porcelain`), whether origin is the official repository, the config-key check, and any `~/.local/bin/hermes*` that runs this tree. It never fetches. Every git call runs with `--no-optional-locks -c core.fsmonitor=false -c core.hooksPath=/dev/null`, because the agent can write the tree.
- **Tests** find the installed source through `HermesInstall::sourceDir()`; where Hermes is not installed (CI) those tests report `skip`, never `ok`. `tests/HermesInstallTest.php` covers install, completeness, the lock, the checks and the no-leftover rules hermetically (a local bare repository, a fake uv in a tarball pinned by sha256, a fake bootstrap Python and pm).
- **No migration code.** No install outside the development checkout existed (the repository is private and the installer held). A stray build from ADR-0009 (and its standalone Python, ADR-0014) is removed by hand, with no Hermes session running: `rm -rf ~/pikkumies/include/hermes-* ~/pikkumies/include/python-3.13.16 && rm -f ~/pikkumies/include/hermes`, then `pikkumies install`.

## Consequences
- Hermes is the unmodified upstream tree at the release the user chose to update to, and moves only when the user asks. Accounts nobody updates stay on their install-day release; security fixes arrive only through an update.
- Trust moves from a reviewed checksum to TLS, GitHub and upstream's release process (accepted by the operator's request). Upstream's package manager installs dependencies from its lock file, which pins transitive versions more tightly than ADR-0009's pip did.
- Disk: the checkout, plus the tools pm always installs (about 1.13 GB, measured above) and the committed dependency environment (385 MB) in `HERMES_HOME`, plus the bootstrap Python. The install downloads them, not only the first update.
- `run` and `cron-tick` also remove `HERMES_RUNTIME_DIR` from Hermes' environment, so an inherited value cannot point pm at another store.
- A later `hermes.lazyInstalls: true` does not undo the recorded decline; `pikkumies run pm install agent-browser` opts back in (pm's own rule).
- On a host without the system library libatomic1 (needed by upstream's Node), pm's attempt to install it with sudo is refused by `setpriv --no-new-privs` and the build stops with pm's error in `local/install.log` (not tested live); the server's administrator installs the package.
- A Hermes release that drops or renames a key we rely on, or breaks the delete guard, cannot start under Pikkumies until Pikkumies is changed; the user sees the reason. The key check is a text check: it catches removals and renames, not changed meanings; the hook test checks the guard's behaviour.
- `pikkumies run update` waits for nothing: it refuses while another session runs, and the user closes it.
- A moved-aside `hermes.broken-*` tree stays until the user removes it; `pikkumies install` names it. Once the tree is complete, an aside that is an unchanged copy of its public release is removed (amendment 2026-11-13).
- When a check fails after `/update` inside a session, the next start refuses; the user can still see the reason with `pikkumies doctor`.
- `/update` inside a session runs Hermes' updater without setpriv (the session itself is not wrapped). On a terminal its libatomic step asks for the sudo password, which the user can decline; `pikkumies run update` is the path that can never escalate.

## Live check (when HermesConfig or the update path changes, or doctor reports drift)
In a throwaway HOME (never the real `~/.hermes`): `pikkumies install` until `local/install.log` says ready; `pikkumies doctor`; `pikkumies run skills list`; `pikkumies run hooks test pre_tool_call --for-tool terminal` with a destructive command (blocked); `pikkumies run update --yes`; `pikkumies doctor` again; run a daily `pikkumies update` and confirm the tree survives; check `~/.local/bin` and the shell rc files are untouched and `~/.local/share/uv` and `~/.cache/uv` were not created, and the sizes of the tree, `local/hermes/tools`, `local/hermes/installs` and `local/hermes/bootstrap-python`.

## References
- [ADR-0001](0001-layout-install-and-update.md) (layout), [ADR-0003](0003-hermes-integration.md) (HERMES_HOME), ADR-0009 (superseded), [ADR-0013](0013-daily-auto-update-from-the-user-crontab.md) (daily update), ADR-0014 (standalone Python, no longer used), [ADR-0020](0020-deletes-need-the-users-approval.md) (approvals), ADR-0021 (lazy installs), ADR-0025 (setpriv), [ADR-0026](0026-hermes-uses-only-its-own-logins.md) (own logins)
- Upstream source: `setup-hermes.sh`, `scripts/install.sh`, `pm/lock.json`, `pm/cli.py`, `pm/defaults.py`, `pm/packages.py`, `pyproject.toml`, `hermes_cli/update_channel.py`, `hermes_cli/source_releases.py`, `hermes_cli/_launchers.py`, `hermes_cli/venv_sync.py`, `hermes_cli/update_cmd.py`, `hermes_cli/update_cmd_stash.py`, `pm/client.py`, `pm/libatomic.py`, `pm/environments.py`, `hermes_cli/hooks.py`

## Addendum 2026-10-17: a preinstalled account builds the runtime later
The operator, 2026-10-17: "infact pikkumies should be preinstalled ..... in most cases that is, if enough ram." PMSS now runs the installer for each new account with at least 1000 MiB RAM ([PMSS ADR 0090](https://github.com/MagnaCapax/PMSS/blob/main/docs/adr/0090-separate-per-user-pikkumies-installer.md)), with `PIKKUMIES_SKIP_HERMES=1`, so account creation clones Pikkumies and writes its config but starts no build. Accounts created together, as when a server's users move to a new one, would otherwise each start a 2 GB build at the same moment.

The runtime then builds the first time either of two things happens:
- The account's daily `pikkumies update` runs. Its post-update step already builds where no tree exists, and the time of day comes from the uid, so neighbouring accounts build minutes apart.
- The user runs `pikkumies`. A session with no runtime used to print "Hermes is not installed yet" and exit; it now starts the build (`HermesInstall::ensure`, with its quota check), says so, and exits. The user runs `pikkumies` again when `pikkumies doctor` shows it ready.

## Addendum 2026-10-17: an automatic build leaves 10% of the quota free
The preinstall also reaches accounts that already hold the customer's data, and on those nobody asked for the 2 GB build. The room check alone only required the build's own size free, so an account with 2.6 GB left would end with almost nothing, and its downloads would then stop at the quota. An unattended build (the daily update's post-update step) now also keeps `HermesInstall::UNATTENDED_RESERVE` (10%) of both the disk quota and the file quota free; when it cannot, it skips and says why. A build the user starts by running `pikkumies` or `pikkumies install` keeps the old check, because the user chose to spend that space. Test: `tests/QuotaFilesRoomTest.php`.

## Addendum 2026-10-17: an automatic build runs at idle priority
Preinstalled accounts on a busy host build their runtimes at their own daily update times, a few minutes apart. On a node already short of CPU or disk time, those builds would compete with the downloads of the account and its neighbours. The unattended build now runs through `CronTick::lowPriority` (ionice idle class, nice 19), the same rule as the cron tick. A build the user starts keeps normal priority: in the idle I/O class it could wait indefinitely on a saturated disk while the user waits for it. Test: `tests/CronTickIdleTest.php`.

## Addendum 2026-10-19: the dashboard builds its web page when it is first started
The operator asked on 2026-10-19 for the Hermes web dashboard on PMSS, run as Pikkumies. The live pilot that day found that `pikkumies run dashboard` cannot start on a fresh install. The install (`pm.cli install`) builds no `hermes_cli/web_dist`. Hermes' own build at dashboard launch is not explicit, and with `security.allow_lazy_installs: false` ([ADR-0021](0021-web-access-off-unless-configured.md)) it prepares the Node packages with `--no-install` and stops: "Workspace dependencies are stale or missing and lazy installs are disabled; run an explicit build/update" (`hermes_cli/main_dashboard.py` `_resolve_dashboard_web_dist`, `hermes_cli/main_web_build.py` `_do_build_web_ui`, `hermes_cli/source_build.py` `prepare_source_dependencies`; Hermes v0.22.2). In the pilot, `pikkumies run update` built the page, in 191 to 376 s.

Options considered:
- Build the page at install. Every account, preinstalled PMSS accounts included, would pay minutes, the Node packages and the disk for a page few open.
- Turn lazy installs on. That undoes ADR-0021.
- Start `pikkumies run update` from the dashboard. That updates Hermes when nobody asked for an update.
- Build when the dashboard is first started, with Hermes' own explicit builder. Chosen.

Decision:
- `pikkumies run dashboard` checks for `pikkumies/hermes/hermes_cli/web_dist/index.html` when it is about to start a server. It does not check for `--stop`, `--status`, `--skip-build`, `register` or help, or when `HERMES_WEB_DIST` names the user's own build. When the page is missing, Pikkumies first says that the build takes several minutes. It then runs the builder that `hermes update` itself calls, `hermes --run-module hermes_cli.source_build --source pikkumies/hermes` (`source_build.py` `build_update_products`, which installs the Node packages with `explicit=True`; the launcher's `--run-module`, `hermes_cli/_launchers.py`). This is no git operation and no new release, and lazy installs stay off.
- The builder writes the checkout (the Node packages, the page, and the TUI when that is stale), and it runs the rest of the update's build step: Python extras that configured features lack, and the memory-provider and plugin migrations (`source_build.py:134-230`). It therefore runs as an update does: with the Hermes lock alone, which is refused while another session or job runs, under `setpriv --no-new-privs`, refused on a root-capable host without setpriv, and with Pikkumies' Hermes environment (`HermesConfig::env()`). The dashboard starts only when the page exists afterwards. Otherwise Pikkumies stops and names `pikkumies run update`, which builds the page too and keeps it current with later Hermes releases (`build_update_products`).
- A running dashboard holds the shared Hermes lock for its whole life, as any session does, so `pikkumies run update` refuses while it runs. The refusal now says so and names `pikkumies run dashboard --stop`.

Consequences: the first dashboard start takes minutes and downloads the page's Node packages into the account. Its disk use was not measured, and the install's room check does not cover it. Not verified live in this change: the build through `--run-module` on an account, and its time and size. Test: `tests/HermesWebUiTest.php`.

## Addendum 2026-10-19: the first session waits for the runtime
The first addendum above had a session with no runtime start the build and exit, telling the person to run `pikkumies` again later. Under [ADR-0073](0073-no-questions-no-deferrals-one-reviewed-exception.md) (no deferred work) that hand-back is a deferral, and a preinstalled PMSS account hits it on its very first `pikkumies`.
- A session with no runtime still starts the build through `HermesInstall::ensure` (its quota check and normal priority unchanged), or finds it running, and then waits for it in the foreground (`lib/HermesWait.php`). On a terminal one line is redrawn every 2 s with the time so far and the last line of the build log, control characters removed; without a terminal a line is printed once a minute. When the runtime is ready it says so and the start goes on: the terms, generation and the session.
- The wait is keyed on the build lock: it ends when the runtime is ready, or with the reason when the build stops without one (the log's last line, and that `pikkumies install` builds again), has not taken its lock within 20 s, or still holds it after 30 minutes (taken as hung; a build usually takes a few minutes). When nothing is building (no room, no network, a left-over tree, `PIKKUMIES_SKIP_HERMES=1`) there is nothing to wait for: the start stops at once with `ensure`'s reason.
- Ctrl-C ends only the wait: the build runs on under `nohup`, and the next `pikkumies` waits for it again.
- Not changed: a build the daily update started keeps its idle priority, so a first session that finds one running waits for that build, which can be slower on a busy disk. Not measured.
- Tests: `tests/HermesWaitTest.php`, `tests/HermesInstallTest.php`.

## Amendment 2026-10-19: Eternal update hold
`pikkumies run update` takes the shared Eternal lifecycle lock and terminates managed Eternal windows before changing the Hermes tree. The records remain so cron supervision can resume them. See [ADR-0075](0075-eternals-primary-ask-and-ui.md).

## Addendum 2026-10-21: a build-only verb for the platform launcher
The PMSS Power user launcher starts the dashboard with `--skip-build` and waits about ten seconds for it, so on a fresh account the first start found no page and failed (live QA on a throwaway seedbox, 2026-10-21: Hermes printed "--skip-build was passed but no web dist found"). `pikkumies ui web-build` runs the same build as the dashboard start above, through the same function in `bin/pikkumies` (`buildWebUi`), and starts no server. The launcher runs it detached when the page is missing and shows its setting-up page until the page exists. It prints `Web page ready.` and exits 0 when the page is there, or names why not and exits 1.

## Amendment 2026-11-03: install no newer than the newest checked release

Hermes v0.22.6 (tag of 2026-11-02, commit f0d94882) removed its built-in browser tools, and with them
`browser.restrict_evaluate`, which the browse guard of [ADR-0077](0077-isolated-browser-in-a-private-network-namespace.md) sets (`hermes_cli/config_defaults.py`, its
"REMOVAL NOTE"). `HermesInstall::CONFIG_FACTS` therefore refuses to start that checkout, and every new install
since that tag got a Hermes that Pikkumies will not start (seen on a fresh QA account, released and candidate
builds alike). Install now takes the newest stable tag no newer than `HermesInstall::NEWEST_CHECKED` (0.22.5).
Raising it is a reviewed change: move the browse guard to the new browser first. `hermes update` by the person
is unchanged; a checkout it moves past the checked facts is still refused at start, with the reason.
Follow-up for lifting the bound: in v0.22.6 the core browser is the `browser_exec` tool (the same REMOVAL NOTE:
"browser_exec is the only core browser"), so the browse guard has to be expressed against it before
`NEWEST_CHECKED` moves. An install made between the v0.22.6 tag and this change holds a v0.22.6 checkout that
Pikkumies refuses to start; this change does not move it (the checkout is the person's, ADR-0033).

## Amendment 2026-11-03 (second): rebuild a refused newer release

An install made between the v0.22.6 tag and the bound kept a checkout Pikkumies refuses, and nothing moved it back:
`ensure()` left any complete tree alone. It now treats one kind of complete tree as not installed: an unmodified
checkout of the official repository at a stable tag newer than `NEWEST_CHECKED`, missing a `CONFIG_FACTS` key, that
never passed `verify()` (no `local/hermes-verified.json`). Pikkumies installed that tree and can never start it.
`pikkumies install` and the daily update (`post-update`) move it aside to `pikkumies/hermes.refused-<tag>-<UTC time>`
(never deleted), write one line to `local/hermes-heal.log`, and build the checked release. A tree with the person's
own changes, another origin, or a recorded verified start stays where it is, and HERMES_HOME (`local/hermes`, the
person's sessions and memories) is not touched.
The rebuild's room check is sized from the refused tree, not from a fresh build's 65,000 files: with that number a
full-size QA account (75,437 of 150,000 files in use) never healed on the daily update. Measured on that account
(2026-11-03): the move costs nothing, and the v0.22.5 rebuild beside a 23,360-entry, 367 MB v0.22.6 tree added 35,547
files and about 715 MB (the new tree, plus about 18,000 files the environment in HERMES_HOME gained). The check asks for
twice the tree's entries and two and a half times its bytes, with the usual reserve for an automatic build.

When the account has no room to keep the refused tree aside but has room once it is gone, the tree is deleted
instead of moved, and only when `git status --ignored` shows nothing but build output (`HermesInstall::BUILD_OUTPUT_*`:
`.hermes/`, `hermes_cli/web_dist/`, `node_modules/` and `__pycache__/` at any depth, `.pyc` files, the version file and
the bootstrap stamp) and `describe` is the tag: the tree is then byte-equal to the public release apart from what the
next build makes again, so the upstream tag is its copy. That room check asks for the refused tree's entries once and
one and a half times its bytes. The deletion is one line in `local/hermes-heal.log`; HERMES_HOME and `~/.hermes` are
never touched. This exception to "never deleted" is the decision of the orchestrating agent (2026-11-03), not an
operator ruling: an account at 85% of its file quota otherwise stays refused.

## Amendment 2026-11-06: the daily update rebuilds an incomplete tree once
An incomplete tree, a build that failed or stopped, used to wait for `pikkumies install`, which few people run, so it
stayed broken: a read-only count on 2026-11-03 found 62 incomplete trees of 762, while every daily update printed the
hint. The daily update now does what `pikkumies install` does, once: it moves the tree aside to
`pikkumies/hermes.broken-<UTC time>`, writes one line to `local/hermes-heal.log` and builds again, under the same room
check and low priority as any unattended build. Nothing is deleted, so a person's own changes in the tree stay in the
aside. When any `hermes.broken-*` aside already exists, a rebuild has run or the person kept one, and the tree waits
for `pikkumies install` as before, so a failure that repeats does not rebuild every day. This is the decision of the
orchestrating agent (2026-11-06), not an operator ruling.

## Addendum 2026-11-12: the delete guard's own log row counts as its block

The start check needs a block answer from `hermes hooks test`, and evidence that the delete guard made it. Until now the evidence was the guard's text in the answer. But the answer is the first block of the units (`HookAnswers::mergePreToolCall`, [ADR-0030](0030-hooks-as-units-run-by-one-orchestrator.md)). On a busy machine, a unit that runs before the guard can fail closed on its short timeout, and then the answer carries that unit's message. mkfs was still refused, and the guard had blocked it, but the check refused every start: three in a row on one busy shared host. The check now also accepts the guard's own row in the hook log (`local/logs/hooks/`, `guard/guard-destructive`, outcome `block`) written during that test. A block answer is still required. Rejected: preferring the guard's message in the merge (ADR-0030 merges as Hermes does), and retrying the test (on a busy machine a retry fails the same way). This is the decision of the orchestrating agent (2026-11-12), not an operator ruling.

## Amendment 2026-11-13: trees set aside are removed once the tree is complete
A build that failed was moved aside to `pikkumies/hermes.broken-<UTC time>` and kept, with no end: an account that needed
three attempts kept three asides of about 370 MB and 22,000 files each, about 1.1 GB and 66,000 files of its quota, after
the fourth build had succeeded. The broken aside has two jobs: it keeps anything of the person's that was in the tree, and
while the tree is incomplete it tells the daily update that a rebuild already ran. Once the tree is complete it does
neither for an aside with nothing of the person's in it. `ensure()` now removes, when the tree is complete and not refused,
each `hermes.broken-*` and `hermes.refused-*` aside that passes the same test as the 2026-11-03 deletion
(`onlyReleaseAndBuildOutput` at the aside's own tag: official origin, clean, only build output ignored), so the public tag is
its copy. It is renamed to `<name>.deleting` first, so a removal that stops part-way is finished on the next run; each one
is a line in `local/hermes-heal.log` and is named in ensure()'s line. An aside with the person's changes, one without a
checkout, and a symlink stay. If the tree breaks again later, the daily update rebuilds it once more, since no aside is
left. HERMES_HOME and `~/.hermes` are not touched. This is the decision of the orchestrating agent (2026-11-13), not an
operator ruling.

## Addendum 2026-11-23: build runs each pm install step at most twice

Each `pm.cli install` step in `HermesInstall::build()` now runs once more when it exits nonzero, as a bounded mitigation
for upstream's fixed timeouts on slow-read hosts (the 30 s smoke-import in `pm/runtime_stage.py` and the 1800 s uv sync;
mcxPikkumies#15). The second run keeps what the first downloaded (the clone, uv, bootstrap Python and uv cache). The reason is run-to-run variance on busy hosts, not a warm page cache, which measurements showed is gone within about a minute. Its benefit is not measured yet,
and it does not fix the upstream timeouts or host I/O. `addExtra()` stays single-attempt because it is a foreground
settings toggle. This differs from the 2026-11-12 rejection of a hooks-test retry: that check had an in-repo
deterministic signal, the delete guard's own log row, whereas this timeout is upstream, has no such signal and leaves
the upstream tree unmodified. This is the decision of the orchestrating agent (2026-11-23), not an operator ruling.

## Amendment 2026-11-23: a refused release a Hermes update moved forward is named and rebuilt by `pikkumies install`
The 2026-11-03 rebuild left a tree alone once `local/hermes-verified.json` existed ("a recorded verified start stays where it
is"). That file only says that some earlier commit passed `verify()`. A person who builds at v0.22.5, starts it, and later runs
`hermes update` keeps the file, and the checkout moves to a release whose `CONFIG_FACTS` key is gone: every start is refused,
`ensure()` printed "installed", and `refusedNewerRelease()` returned nothing, so doctor and the refused start named no command.
The only way back was renaming the checkout by hand (seen on three accounts in two weeks), and the update skill
tells the in-account agent not to touch the checkout.
Now: `refusedNewerRelease()` answers one question, whether the complete tree is an unmodified official checkout at a stable
tag newer than `NEWEST_CHECKED` that lacks a checked key. It takes the tag from `status()` (`git describe`), which finds a tag
that is loose or annotated as well as a clone's packed one. It ran no git before and still runs none on a startable tree: the
key check is files only and comes first. `packedTagAtHead()` is gone: it read `packed-refs` only, and a Hermes update fetches
the tag as a loose ref. `refusedFix()` therefore names `pikkumies install` for a verified tree too, in doctor and in the
refused start. Who may replace the tree is `ensure()`'s decision:
- `pikkumies install` (the command the refusal names): always. The old tree is moved to `hermes.refused-<tag>-<UTC time>`,
  never deleted unless it is an unchanged public release with no room (2026-11-03), and HERMES_HOME is not touched.
- The daily update, a `pikkumies update` the person started, and the first start's runtime wait: only a tree that never
  passed `verify()` (no marker file), as before. For a verified one they return the "installed" line with the way back
  appended. Rebuilding it unattended would undo the person's update every time they repeat it, with an aside of about 23,000
  entries each time (a v0.22.6 tree on a QA account, 2026-11-03).
Rejected: widening the unattended rule to a marker that does not name HEAD (the loop above); an aside-count once-guard for
the daily update (more state for a case the person can settle with one command); reading `refs/tags/` by hand (annotated tags
hold the tag object, not the commit, so HEAD never equals the loose ref without unpacking objects).
Not changed: `pikkumies run update` still moves the tree past `NEWEST_CHECKED` (upstream's updater has no target tag); stopping
it before it does is a separate change. A tree with the person's own changes or another origin is not refused and stays. This
is the decision of the orchestrating agent (2026-11-23), not an operator ruling.

## Live coverage amendment (2026-12-25)

Keep network installs out of the PHP matrix. Run Live install weekly, on demand and when its workflow changes on main.
Check the installed skill names, runtime assumptions, session defaults, cron and telemetry before starting the CLI.
The launcher smoke tests use a dummy key and a loopback endpoint because even local commands require a configured key.
Run the pinned rffmpeg install independently so an upstream Hermes outage cannot hide a media regression.
Both jobs require a successful test process and zero skips. Ordinary offline runs still report missing prerequisites.

The upstream updater can move beyond the checked browser release. A successful upstream update followed by the
ADR-0077 refusal must name the existing install remedy. Live install verifies another launch is refused, explicitly
reinstalls, checks the original commit and starts again. Other update failures still fail CI. No automatic rollback
is added to user accounts.
