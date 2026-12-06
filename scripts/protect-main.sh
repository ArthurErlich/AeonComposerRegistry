#!/usr/bin/env bash
# One-time (re-runnable) setup: require the PR checks on `main` using the Gitea `tea` CLI.
# `tea branches protect` cannot set status-check contexts, hence `tea api`.
# Usage: scripts/protect-main.sh [owner/repo]   (default: derived from the git remote)
set -euo pipefail

REPO="${1:-$(git config --get remote.origin.url | sed -E 's#^.*[:/]([^/]+/[^/]+)$#\1#; s#\.git$##')}"

tea api -X PATCH "repos/${REPO}/branch_protections/main" -d '{
  "enable_status_check": true,
  "status_check_contexts": [
    "plugin-checks / version-changelog (pull_request)",
    "plugin-checks / package (pull_request)",
    "plugin-checks / phpunit (pull_request)"
  ]
}'
