#!/usr/bin/env bash
# tools/deploy.sh — ship a release, keep the last few, roll back in one command
# (audit 2026-12-05, finding 19).
#
#   tools/deploy.sh deploy [git-ref]     build a new release from the repository and switch to it
#   tools/deploy.sh rollback [release]   switch back to the previous release (or the one named)
#   tools/deploy.sh list                 the releases kept, newest first, and which is live
#
# Layout under AV_DEPLOY_ROOT (the web server's document root points at current/):
#
#   releases/20261206-101500-0c2be44/   one checkout per deploy, never edited in place
#   shared/                             what outlives a release: .env, .htaccess, the
#                                       SQLite files, uploads, private data, caches
#   current -> releases/…               switched atomically (rename), so no request ever
#                                       sees half a release
#
# A deploy: clone the ref → link shared/ in → boot check → run pending migrations
# (php tools/migrate.php up) → switch current → health check → keep the newest
# AV_DEPLOY_KEEP (default 5). If the health check after the switch fails, it
# switches straight back and says so.
#
# Rollback switches code only. Migrations go forward only: a release that ran a
# migration leaves its tables and columns behind, which the older code ignores —
# that is why a migration may add but never drop or rename in the same release
# (docs/adr/0002-forward-only-migrations.md).
#
# Settings (environment):
#   AV_DEPLOY_ROOT    required — e.g. /home/afrovan/site
#   AV_DEPLOY_REPO    the git URL to deploy from (default: this checkout's origin)
#   AV_DEPLOY_KEEP    releases to keep (default 5, at least 2 so a rollback exists)
#   AV_HEALTH_URL     e.g. https://afrovanguard.org.ng/health.php — checked after the switch
#   AV_DEPLOY_PHP     the PHP binary (default: php)
set -euo pipefail

ROOT="${AV_DEPLOY_ROOT:-}"
KEEP="${AV_DEPLOY_KEEP:-5}"
PHP="${AV_DEPLOY_PHP:-php}"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
REPO="${AV_DEPLOY_REPO:-$(git -C "$HERE" remote get-url origin 2>/dev/null || echo "$HERE")}"

# What outlives a release. Files and folders, relative to the site root.
SHARED=(.env config.php .htaccess .htpasswd
        db/diary.sqlite db/ngv.sqlite db/private db/cache
        uploads data/tts data/ngv-mou data/afg-events.json
        donations.json contacts.json projects/sts/ceo/api/data
        downloads/meeting-recorder Images)

say() { printf '%s\n' "$*"; }
die() { printf 'deploy: %s\n' "$*" >&2; exit 1; }

[ -n "$ROOT" ] || die "set AV_DEPLOY_ROOT (the folder that holds releases/, shared/ and current)"
[[ "$KEEP" =~ ^[0-9]+$ ]] && [ "$KEEP" -ge 2 ] || die "AV_DEPLOY_KEEP must be a number, at least 2"
mkdir -p "$ROOT/releases" "$ROOT/shared"

releases() { find "$ROOT/releases" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort -r; }
live() { [ -L "$ROOT/current" ] && basename "$(readlink "$ROOT/current")" || true; }

switch_to() {   # atomic: a new link beside the old, renamed over it
  local rel="$1"
  [ -d "$ROOT/releases/$rel" ] || die "no release $rel"
  ln -sfn "releases/$rel" "$ROOT/current.next"
  mv -Tf "$ROOT/current.next" "$ROOT/current"
  printf '%s %s %s\n' "$(date -u +%FT%TZ)" "$2" "$rel" >> "$ROOT/releases.log"
}

healthy() {     # the URL if one is set, else the release's own health.php from the CLI
  local out
  if [ -n "${AV_HEALTH_URL:-}" ]; then
    out="$(curl -fsS --max-time 20 "$AV_HEALTH_URL" 2>/dev/null)" || return 1
  else
    out="$(cd "$ROOT/current" && "$PHP" health.php 2>/dev/null)" || return 1
  fi
  printf '%s' "$out" | grep -q '"ok":true' || return 1
  printf '%s' "$out" | grep -q '"schema":"needs_attention"' && return 1
  return 0
}

link_shared() {
  local rel="$1" p
  for p in "${SHARED[@]}"; do
    [ -e "$ROOT/shared/$p" ] || continue
    mkdir -p "$(dirname "$rel/$p")"
    # A tracked placeholder (uploads/.htaccess) moves into shared/ once, then the folder is linked.
    if [ -d "$rel/$p" ] && [ ! -L "$rel/$p" ]; then
      cp -an "$rel/$p/." "$ROOT/shared/$p/" 2>/dev/null || true
      rm -rf "${rel:?}/$p"
    fi
    ln -sfn "$ROOT/shared/$p" "$rel/$p"
  done
}

prune() {
  local n=0 r cur; cur="$(live)"
  while read -r r; do
    n=$((n + 1))
    [ "$n" -le "$KEEP" ] && continue
    [ "$r" = "$cur" ] && continue
    rm -rf "${ROOT:?}/releases/${r:?}"
    say "  pruned $r"
  done < <(releases)
}

cmd="${1:-}"
case "$cmd" in
  deploy)
    ref="${2:-main}"
    stamp="$(date -u +%Y%m%d-%H%M%S)"
    tmp="$ROOT/releases/.building-$stamp"
    trap 'rm -rf "$tmp"' EXIT
    say "Cloning $ref…"
    git clone -q --depth 1 --branch "$ref" "$REPO" "$tmp" 2>/dev/null \
      || { git clone -q "$REPO" "$tmp" && git -C "$tmp" checkout -q "$ref"; } \
      || die "could not check out $ref from $REPO"
    sha="$(git -C "$tmp" rev-parse --short=7 HEAD)"
    rel="$stamp-$sha"; n=1
    while [ -e "$ROOT/releases/$rel" ]; do n=$((n + 1)); rel="$stamp-$sha-$n"; done   # two deploys in one second
    rm -rf "$tmp/.git"
    link_shared "$tmp"
    say "Boot check…"
    (cd "$tmp" && "$PHP" -r 'require "lib/bootstrap.php"; echo "ok\n";' >/dev/null) || die "the new release does not boot — nothing switched"
    say "Migrations…"
    (cd "$tmp" && "$PHP" tools/migrate.php up) || die "migrations failed — nothing switched (php tools/migrate.php status says why)"
    mv "$tmp" "$ROOT/releases/$rel"
    trap - EXIT
    prev="$(live)"
    switch_to "$rel" deploy
    say "Live: $rel"
    if ! healthy; then
      if [ -n "$prev" ]; then
        switch_to "$prev" auto-rollback
        die "health check failed after the switch — switched back to $prev. $rel is kept for a look."
      fi
      die "health check failed after the switch, and there is no earlier release to go back to"
    fi
    say "Healthy."
    prune
    ;;
  rollback)
    cur="$(live)"
    [ -n "$cur" ] || die "nothing is live yet"
    if [ -n "${2:-}" ]; then target="$2"
    else target="$(releases | awk -v c="$cur" 'f { print; exit } $0 == c { f = 1 }')"; fi
    [ -n "$target" ] || die "no release older than $cur is kept"
    [ "$target" != "$cur" ] || die "$target is already live"
    switch_to "$target" rollback
    say "Rolled back: $cur → $target (code only; migrations stay — they only ever add)."
    healthy || say "WARNING: the health check fails on $target too. Look at health.php's output."
    ;;
  list)
    cur="$(live)"
    releases | while read -r r; do [ "$r" = "$cur" ] && say "* $r (live)" || say "  $r"; done
    ;;
  *)
    say "tools/deploy.sh deploy [git-ref] | rollback [release] | list   (AV_DEPLOY_ROOT must be set)"
    exit 2
    ;;
esac
