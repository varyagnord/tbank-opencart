---
name: tbank-marketplace-publish
description: Publish a verified GitHub release of the T-Bank OpenCart payment module to LiveOpenCart 3815 and ProDelo 3023, or verify a previous marketplace publication.
---

# T-Bank marketplace publication

For an authorized release of the T-Bank payment module, use the versioned coordinator. Run the command from the module checkout with the published GitHub release version.

```bash
python3 scripts/publish-marketplaces.py X.Y.Z --apply
```

Omit `--apply` for a read-only plan. Use `--only liveopencart` or `--only prodelo` for explicit single-site scope.
The coordinator validates the three packages against GitHub and SHA256SUMS, identifies each listing, backs it up, preserves its text and options, and independently verifies saved files. It prefers headless publication. If the headless ProDelo session requires authentication, the coordinator opens a dedicated window of the signed-in Yandex Browser on KDE Wayland. The window is minimized during archive verification and closed after use. The workstation needs `qdbus-qt6`, `ydotool`, `ydotoold`, `wl-copy`, `wl-paste`, and permission to use `/dev/uinput` for this fallback.

Reuse the same command after interruption. It resumes the release from private evidence in `${XDG_STATE_HOME:-~/.local/state}/ocpublisher/tbank/X.Y.Z`. A submitted ProDelo Save with an inconclusive readback requires reconciliation in the existing run. Report the two concise outcomes. Inspect private logs or adapter code only if the command fails. Never include receipts, snapshots, credentials or profile data in Git.
