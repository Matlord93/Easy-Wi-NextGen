#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIST="${1:-$ROOT/dist/core-release}"
DIST="$(realpath -ms -- "$DIST")"
VERSION="${VERSION:-$(cat "$ROOT/VERSION")}"
RELEASE_CHANNEL="${RELEASE_CHANNEL:-stable}"
export RELEASE_CHANNEL
TAG="v${VERSION}"
BUILD_DATE="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
GIT_SHA="$(git -C "$ROOT" rev-parse HEAD)"

rm -rf "$DIST" && mkdir -p "$DIST/work"
(
  cd "$ROOT"
  python3 scripts/ci-changelog.py --tag "$TAG" --output "$DIST/CHANGELOG.md" \
    --release-changelog "$DIST/work/release-changelog.md"
)

prepare_tree(){
  local mode="$1"
  local target="$DIST/work/$mode"
  mkdir -p "$target"
  rsync -a --delete \
    --exclude 'var/cache/' --exclude 'var/log/' --exclude '.env.local' --exclude '.env.*.local' --exclude 'secrets/' \
    "$ROOT/core/" "$target/"
  mkdir -p "$target/var/cache" "$target/var/log"
  printf '%s\n' "$VERSION" > "$target/VERSION"
  cp "$DIST/CHANGELOG.md" "$target/CHANGELOG.md"
  bash "$ROOT/scripts/prepare-minecraft-catalog.sh" "$target"
  if [[ "$mode" == "novendor" ]]; then rm -rf "$target/vendor"; fi
}

pack(){
  local mode="$1"
  local base="core-${mode}-${VERSION}"
  (cd "$DIST/work/$mode" && zip -qr "$DIST/${base}.zip" .)
  (cd "$DIST/work/$mode" && tar -czf "$DIST/${base}.tar.gz" .)
}

prepare_tree full
prepare_tree novendor
pack full
pack novendor

(
 cd "$DIST"
 sha256sum core-*.zip core-*.tar.gz > checksums.sha256
)

cat > "$DIST/manifest.json" <<JSON
{
  "version": "$VERSION",
  "tag": "$TAG",
  "git_sha": "$GIT_SHA",
  "build_date": "$BUILD_DATE",
  "migrations": true,
  "artifacts": [
    "core-full-$VERSION.zip",
    "core-full-$VERSION.tar.gz",
    "core-novendor-$VERSION.zip",
    "core-novendor-$VERSION.tar.gz"
  ]
}
JSON

python3 - "$DIST" "$VERSION" "$BUILD_DATE" <<'PY'
import json, pathlib, hashlib, os, sys

dist, version, build_date = sys.argv[1:]
root=pathlib.Path(dist)
repo=os.environ.get('GITHUB_REPOSITORY','example/repo')
tag='v'+version
channel=os.environ.get('RELEASE_CHANNEL','stable').strip().lower()
if channel == 'alpha':
    channel = 'dev'
if channel not in {'stable','beta','dev'}:
    raise SystemExit(f'Unsupported RELEASE_CHANNEL: {channel}')
notes=(root/'work'/'release-changelog.md').read_text(encoding='utf-8').strip()
release={"version":version,"date":build_date[:10],"channel":channel,"migrations":True,"min_php":"8.3","min_db":{"mysql":"8.0"},"artifacts":{},"changelog":notes}
for name,key in [
 (f'core-full-{version}.zip','core_full_zip'),
 (f'core-full-{version}.tar.gz','core_full_targz'),
 (f'core-novendor-{version}.zip','core_novendor_zip'),
 (f'core-novendor-{version}.tar.gz','core_novendor_targz')]:
 p=root/name
 release['artifacts'][key]={"url":f"https://github.com/{repo}/releases/download/{tag}/{name}","sha256":hashlib.sha256(p.read_bytes()).hexdigest(),"size":p.stat().st_size}
feed={"latest":{channel:version},"releases":[release]}
(root/'feed.json').write_text(json.dumps(feed,indent=2,ensure_ascii=False)+"\n", encoding='utf-8')
PY

echo "Artifacts created in $DIST"
