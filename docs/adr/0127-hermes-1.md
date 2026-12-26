# ADR-0127: Run Hermes 1.x with the account browser policy

## Metadata
- Author: Codex
- Date: 2026-12-26
- Status: Accepted. Amends [ADR-0033](0033-vanilla-hermes-git-checkout-updated-separately.md) and [ADR-0077](0077-isolated-browser-in-a-private-network-namespace.md).

## Context
Hermes 1.1.1 moved the approval, file guard, hook and terminal session readers.
It removed the agent-browser integration and its JavaScript evaluation setting.
Its browser_exec runs Python on the host outside the account browser's network namespace.

## Options considered
Keeping 0.22.5 prevents upgrades. Ignoring every missing key loses the startup checks.
A layout-specific check lets both versions run while retaining the actual hook tests.

## Decision
- Install v1.1.1. Keep existing releases until an explicit Hermes update.
- Check the readers in the installed layout. Require terminal breadcrumbs on Eternal hosts.
- Keep legacy browser checks for the old adapter. Exclude browser-use and browser-cdp in new seeds.
  The pre-tool guard also refuses direct browser execution, CDP and dialog calls on existing accounts.
  On the new layout require the actual Hermes hook runner to return the browser refusal before caching verification.
- Live CI must install fresh and upgrade from v0.22.5. Both must reach the checked release,
  start the CLI and complete a one-shot request against a local fixture.

## Consequences
Hermes 1.x works without native browser automation. The guarded adapter still requires
the legacy dependency and isolation checks. Tool hooks cannot isolate arbitrary shell commands.
The update job flags a newer upstream release for qualification.

## References
- [Hermes v1.1.1](https://github.com/NousResearch/hermes-agent/tree/v1.1.1)
- [Browser defaults](https://github.com/NousResearch/hermes-agent/blob/v1.1.1/hermes_cli/config_defaults.py)
- [Tty session reader](https://github.com/NousResearch/hermes-agent/blob/v1.1.1/hermes_cli/terminal_breadcrumbs.py)
