#!/bin/bash
# The remote half of deploy.yml's "Deploy the code" step. The workflow streams this file over ssh (bash -s) from the
# runner's checkout of the exact commit CI tested, so it is pinned like the rest of the release. It lives in a file
# because GitHub refuses to start a workflow whose run block holds expressions and exceeds 21,000 characters.
# Inputs arrive as environment variables on the ssh command line.
set -euo pipefail
D="$HOME/$SITE"
A="$(find "$D" -maxdepth 2 -name artisan -type f -exec dirname {} \; | sort -u)"
if [ "$(printf '%s\n' "$A" | grep -c .)" != 1 ]; then
  echo "expected exactly one Laravel app under the docroot, found: ${A:-none}" >&2
  exit 1
fi
printf '%s\n' "$A"
