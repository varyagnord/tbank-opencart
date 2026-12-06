---
name: tbank-marketplace-publish
description: Publish a verified GitHub release of the T-Bank OpenCart payment module headlessly to LiveOpenCart 3815 and ProDelo 3023, or verify a previous marketplace publication.
---

# T-Bank marketplace publication

For an authorized release run from the module checkout:

```bash
python3 scripts/publish-marketplaces.py X.Y.Z --apply
```

The version must exist as a published GitHub release with the three OpenCart archives and SHA256SUMS. The command checks GitHub digests, identifies both listings, creates private backups, publishes serially, and independently verifies saved files, listing metadata and public visibility. Both adapters run headless. LiveOpenCart replaces its three archive rows. ProDelo appends three rows and verifies that the hashes of the existing downloads match the author backup. Omit `--apply` for a read-only plan. Use `--only liveopencart` or `--only prodelo` for single-site scope.

The default artifact directory is the sibling `payments/T-Bank/X.Y.Z` release directory. Use `--artifacts PATH` for another directory containing the same four verified files.

If the author has just signed into ProDelo in Yandex Browser Beta, reuse that session headlessly:

```bash
python3 scripts/publish-marketplaces.py --import-prodelo-yandex
python3 scripts/publish-marketplaces.py X.Y.Z --apply --only prodelo
```

The import reads only ProDelo cookies into a temporary profile, confirms card 3023, then saves the session encrypted. The author's browser profile is opened read-only. If this session has expired, use the separate sign-in command:

```bash
python3 scripts/publish-marketplaces.py --authorize-prodelo
```

The author completes the site's sign-in and CAPTCHA in the isolated window. The command checks the exact seller card and saves its session encrypted. The encryption key is in the system keyring unless `OCPUBLISH_SESSION_KEY` or `OCPUBLISH_SESSION_KEY_FILE` is configured. The sign-in command closes its window after verification. Repeat the original release command and check both outcomes.

The run directory is `${XDG_STATE_HOME:-~/.local/state}/ocpublisher/tbank/X.Y.Z`. Reuse it after interruption. A ProDelo Save with an unknown outcome is resolved by fresh readback of that run before any new submission. Inspect its log only if the command fails. Keep receipts, snapshots, credentials and profile data outside Git.
