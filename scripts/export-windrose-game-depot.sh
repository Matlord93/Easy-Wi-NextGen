#!/usr/bin/env bash
set -euo pipefail

usage() {
  printf 'Usage: %s sha256:<64 lowercase hex characters> /absolute/new/export-directory\n' "$0"
}

fail() {
  printf 'Windrose depot export: %s\n' "$*" >&2
  exit 1
}

if [[ "${1:-}" == "--help" || "${1:-}" == "-h" ]]; then
  usage
  exit 0
fi
if [[ "$#" != 2 ]]; then
  usage >&2
  exit 2
fi

digest="$1"
destination="$2"
[[ "$digest" =~ ^sha256:[0-9a-f]{64}$ ]] || fail 'supply a pinned publisher image digest'
[[ "$destination" == /* && "$destination" != / &&
   "$(realpath -ms -- "$destination")" == "$destination" ]] ||
  fail 'supply a clean absolute export directory'
(( EUID == 0 )) || fail 'run the exporter as root for agent registration'
command -v docker >/dev/null || fail 'Docker is required to export the official image'
[[ ! -e "$destination" && ! -L "$destination" ]] || fail 'the export directory already exists'

parent="$(dirname -- "$destination")"
directory="$parent"
while :; do
  [[ -d "$directory" && ! -L "$directory" ]] || fail "invalid export ancestor $directory"
  read -r owner mode < <(stat -c '%u %a' -- "$directory")
  [[ "$owner" == 0 ]] || fail "export ancestor $directory must be owned by root"
  (( (8#$mode & 0022) == 0 || (8#$mode & 01000) != 0 )) ||
    fail "export ancestor $directory must be protected from other writers"
  [[ "$directory" == / ]] && break
  directory="$(dirname -- "$directory")"
done

umask 077
work="$(mktemp -d -- "$parent/.windrose-depot.XXXXXX")"
container=''
cleanup() {
  if [[ -n "$container" ]]; then
    docker rm --volumes "$container" >/dev/null || true
  fi
  rm -rf -- "$work"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

image="docker.io/windroseserver/windroseserver@$digest"
docker pull --platform linux/amd64 "$image" >&2
[[ "$(docker image inspect --format '{{.Os}}/{{.Architecture}}' "$image")" == linux/amd64 ]] ||
  fail 'the pinned image must be linux/amd64'
container="$(docker create --platform linux/amd64 "$image")"
if [[ ! "$container" =~ ^[0-9a-f]{64}$ ]]; then
  container=''
  fail 'Docker did not return a container ID'
fi

stage="$work/app"
mkdir -- "$stage"
docker cp "$container:/home/ue_user/app/." "$stage"
docker rm --volumes "$container" >/dev/null
container=''

[[ -d "$stage/R5" && ! -L "$stage/R5" ]] || fail 'the publisher image has no regular R5 directory'
rm -rf -- "$stage/R5/Saved" "$stage/R5/ServerDescription.json"

invalid="$(find "$stage" -xdev \( ! -uid 0 -o \( ! -type d ! -type f \) -o \( -type f -links +1 \) \) -print -quit)"
[[ -z "$invalid" ]] || fail "export contains an unsupported file, link or owner at $invalid"
for path in \
  R5/Binaries/Linux/WindroseServer-Linux-Shipping \
  R5/Plugins/3rdParty/Sentry/Binaries/Linux/crashpad_handler; do
  [[ -f "$stage/$path" && -s "$stage/$path" && -x "$stage/$path" ]] || fail "missing executable $path"
done
for path in \
  Engine/Config/StagedBuild_R5.ini \
  Engine/Binaries/ThirdParty/MsQuic/v220/linux/libmsquic.so.2; do
  [[ -f "$stage/$path" && -s "$stage/$path" ]] || fail "missing runtime file $path"
done
[[ -d "$stage/R5/Content/Paks" ]] || fail 'missing R5/Content/Paks'

chmod -R u+rwX,go-w,ug-s,o-t -- "$stage"
chmod 0700 -- "$stage"
mv --no-clobber --no-target-directory -- "$stage" "$destination"
[[ ! -e "$stage" ]] || fail 'the export directory was created by another process'
printf 'Exported the official Windrose image %s to %s\n' "$digest" "$destination"
