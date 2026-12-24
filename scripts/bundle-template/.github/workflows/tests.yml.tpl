name: Tests

on:
  push:
    branches: [main]
  pull_request:

permissions:
  contents: read

jobs:
  test:
    runs-on: ubuntu-latest
    env:
      KINTAI_PATH: ${{ github.workspace }}/Kintai

    steps:
      - uses: actions/checkout@v4
        with:
          path: bundle

      # The bundle runs inside Kintai: its tests use the real classes, not copies.
      - uses: actions/checkout@v4
        with:
          repository: AudricSan/Kintai
          ref: develop
          path: Kintai

      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.3'
          coverage: none

      - name: Install Kintai
        working-directory: Kintai
        run: composer install --no-interaction --prefer-dist

      - name: Check PHP syntax
        working-directory: bundle
        run: find . -name '*.php' -print0 | xargs -0 -n1 php -l

      - name: Run the tests
        working-directory: bundle
        run: php "$KINTAI_PATH/vendor/bin/phpunit"

      # The browser blocks these silently (Content Security Policy), so no other test would notice.
      - name: No inline scripts or styles
        working-directory: bundle
        run: |
          set -euo pipefail
          if grep -rnE "[[:space:]]on(click|change|submit|input|load|error|focus|blur|dblclick|keyup|keydown)[[:space:]]*=|['\"]on(click|change|submit|input)['\"][[:space:]]*=>|(href|src|action)[[:space:]]*=[[:space:]]*[\"']javascript:|<script>" Views src; then
            echo "::error::Use data-on-click, data-confirm or data-submit-on-change, and <script nonce=\"...\">."
            exit 1
          fi
          if grep -rnE "[[:space:]]style[[:space:]]*=[[:space:]]*[\"']|<style>" Views; then
            echo "::error::Use a CSS file or style_class()."
            exit 1
          fi
