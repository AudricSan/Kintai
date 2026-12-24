name: Release

# Publishes the version written in bundle.json when it reaches main. Nothing to build: Kintai downloads the archive that
# GitHub makes from the tag. A version already published is skipped.

on:
  push:
    branches: [main]

permissions:
  contents: write

jobs:
  release:
    runs-on: ubuntu-latest
    env:
      GH_TOKEN: ${{ github.token }}

    steps:
      - uses: actions/checkout@v4

      - name: Publish the release
        run: |
          set -euo pipefail
          version=$(jq -r .version bundle.json)
          if gh release view "v$version" >/dev/null 2>&1; then
            echo "v$version is already published."
            exit 0
          fi
          awk -v header="## [$version]" 'index($0, header) == 1 { found = 1; next } found && /^## \[/ { exit } found' CHANGELOG.md > notes.md
          if ! grep -q '[^[:space:]]' notes.md; then
            echo "CHANGELOG.md has no \"## [$version]\" section yet: nothing published."
            exit 0
          fi
          gh release create "v$version" --title "v$version" --notes-file notes.md --target "$GITHUB_SHA"
