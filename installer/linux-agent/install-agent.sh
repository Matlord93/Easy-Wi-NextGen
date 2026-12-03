#!/usr/bin/env bash
set -Eeuo pipefail

VERSION="${1:-latest}"
INSTALL_DIR="${EASYWI_AGENT_INSTALL_DIR:-/usr/local/bin}"
CONFIG_PATH="${EASYWI_AGENT_CONFIG:-/etc/easywi/agent.conf}"
UNIT_PATH="/etc/systemd/system/easywi-agent.service"
LOG_PATH="${EASYWI_AGENT_INSTALL_LOG:-/var/log/easywi-agent-installer.log}"
PROXY_URL="${HTTPS_PROXY:-${https_proxy:-${HTTP_PROXY:-${http_proxy:-}}}}"

log() {
  local message="[easywi-linux-agent] $*"
  printf '%s\n' "$message"
  mkdir -p "$(dirname "$LOG_PATH")" 2>/dev/null || true
  printf '%s %s\n' "$(date -u +'%Y-%m-%dT%H:%M:%SZ')" "$message" >>"$LOG_PATH" 2>/dev/null || true
}

fail() {
  log "ERROR: $*"
  exit 1
}

curl_cmd() {
  local args=()
  if [[ -n "$PROXY_URL" ]]; then
    args+=(--proxy "$PROXY_URL")
  fi
  curl -fsSL "${args[@]}" "$@"
}

resolve_tag() {
  local requested="$1"
  if [[ -n "$requested" && "$requested" != "latest" ]]; then
    echo "$requested"
    return
  fi

  curl_cmd 'https://api.github.com/repos/Matlord93/Easy-Wi-NextGen/releases/latest' \
    -H 'Accept: application/vnd.github+json' \
    -H 'User-Agent: easywi-linux-agent-installer' | jq -r '.tag_name'
}


download_first_release_asset() {
  local releaseBase="$1"
  local targetPath="$2"
  shift 2

  local candidate
  for candidate in "$@"; do
    if curl_cmd "${releaseBase}/${candidate}" -o "${targetPath}"; then
      echo "${candidate}"
      return
    fi
  done

  fail "Keines der erwarteten Release-Assets gefunden: $*"
}

verify_checksum() {
  local checksums="$1"
  local file="$2"
  local assetName="$3"
  local expected

  expected="$(awk -v n="$assetName" '$2==n {print $1}' "$checksums" | head -n1)"
  [[ -n "$expected" ]] || fail "Keine Prüfsumme für $assetName gefunden"

  local actual
  actual="$(sha256sum "$file" | awk '{print $1}')"
  [[ "$expected" == "$actual" ]] || fail "Checksum mismatch for $assetName"
}

resolve_arch_suffix() {
  local machine
  machine="$(uname -m)"

  case "$machine" in
    x86_64|amd64)
      echo "amd64"
      ;;
    aarch64|arm64)
      echo "arm64"
      ;;
    *)
      fail "Nicht unterstützte Architektur: ${machine}"
      ;;
  esac
}

resolve_agent_asset() {
  local releaseBase="$1"
  local targetDir="$2"
  local checksumsFile="$3"
  local archSuffix="$4"
  local baseName="easywi-agent-linux-${archSuffix}"
  local suffixes=('.tar.gz' '.zip' '')
  local suffix
  local assetName
  local assetPath

  for suffix in "${suffixes[@]}"; do
    assetName="${baseName}${suffix}"
    assetPath="${targetDir}/${assetName}"

    if ! curl_cmd "${releaseBase}/${assetName}" -o "${assetPath}"; then
      continue
    fi

    verify_checksum "$checksumsFile" "${assetPath}" "${assetName}"
    case "${suffix}" in
      '')
        echo "${assetPath}"
        return
        ;;
      '.tar.gz')
        tar -xzf "${assetPath}" -C "${targetDir}"
        ;;
      '.zip')
        command -v unzip >/dev/null || fail 'unzip fehlt'
        unzip -oq "${assetPath}" -d "${targetDir}"
        ;;
    esac

    if [[ -f "${targetDir}/${baseName}" ]]; then
      echo "${targetDir}/${baseName}"
      return
    fi
  done

  fail "Kein passendes Agent-Asset gefunden (geprüft: ${baseName} mit '', .tar.gz, .zip)"
}

ensure_console_runtime_parents() {
  install -d -m 0755 /etc/tmpfiles.d
  cat > /etc/tmpfiles.d/easywi-console.conf <<'TMPFILES'
d /run/easywi 0751 root root -
d /run/easywi/instances 0751 root root -
TMPFILES
  if [[ -f /etc/tmpfiles.d/easywi-php-fpm.conf ]]; then
    sed -i '/^d \/run\/easywi /d' /etc/tmpfiles.d/easywi-php-fpm.conf
  fi
  # Do not chown or chmod any per-instance directory or socket.
  mkdir -p /run/easywi/instances
  chmod o+x /run/easywi /run/easywi/instances
}

write_systemd_unit() {
  ensure_console_runtime_parents
  local binaryPath="$1"
  local tmpUnit
  tmpUnit="$(mktemp)"

  cat >"$tmpUnit" <<UNIT
[Unit]
Description=EasyWI Agent
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
WorkingDirectory=/var/lib/easywi-agent
ExecStart=${binaryPath} --config ${CONFIG_PATH}
Restart=always
RestartSec=5
Environment=LANG=C.UTF-8
Environment=LC_ALL=C.UTF-8
LimitNOFILE=1048576
RuntimeDirectory=easywi-agent
RuntimeDirectoryMode=0755

[Install]
WantedBy=multi-user.target
UNIT

  if [[ ! -f "$UNIT_PATH" ]] || ! cmp -s "$tmpUnit" "$UNIT_PATH"; then
    install -m 0644 "$tmpUnit" "$UNIT_PATH"
    systemctl daemon-reload
  fi

  rm -f "$tmpUnit"
}

# install_single_binary downloads a single named binary from the release, verifies
# its checksum, and installs it atomically to targetPath with mode 0755.
# Returns 0 on success, 1 if the asset is not found in the release (non-fatal).
install_single_binary() {
  local releaseBase="$1"
  local checksumsFile="$2"
  local assetName="$3"
  local targetPath="$4"
  local tempDir="$5"

  local tmpFile="${tempDir}/${assetName}"
  local tmpBin

  # Try .zip first, then bare binary name
  if curl_cmd "${releaseBase}/${assetName}.zip" -o "${tmpFile}.zip" 2>/dev/null; then
    command -v unzip >/dev/null || fail 'unzip fehlt'
    unzip -oq "${tmpFile}.zip" -d "${tempDir}" || fail "Entpacken von ${assetName}.zip fehlgeschlagen"
    tmpBin="${tempDir}/${assetName}"
    if [[ ! -f "$tmpBin" ]]; then
      log "WARNUNG: ${assetName} nicht in .zip gefunden, überspringe"
      return 1
    fi
    verify_checksum "$checksumsFile" "${tmpFile}.zip" "${assetName}.zip" 2>/dev/null \
      || verify_checksum "$checksumsFile" "$tmpBin" "$assetName" 2>/dev/null \
      || { log "WARNUNG: Keine Prüfsumme für ${assetName} gefunden, überspringe Checksum-Prüfung"; }
  elif curl_cmd "${releaseBase}/${assetName}" -o "${tmpFile}" 2>/dev/null; then
    tmpBin="${tmpFile}"
    verify_checksum "$checksumsFile" "$tmpBin" "$assetName" 2>/dev/null \
      || { log "WARNUNG: Keine Prüfsumme für ${assetName} gefunden, überspringe Checksum-Prüfung"; }
  else
    log "WARNUNG: ${assetName} nicht im Release gefunden, überspringe"
    return 1
  fi

  if [[ -f "$targetPath" ]] && cmp -s "$tmpBin" "$targetPath"; then
    log "Binary bereits aktuell: $targetPath"
  else
    install -m 0755 "$tmpBin" "$targetPath"
    log "Binary installiert: $targetPath"
  fi
  return 0
}

main() {
  command -v curl >/dev/null || fail 'curl fehlt'
  command -v jq >/dev/null || fail 'jq fehlt'
  command -v sha256sum >/dev/null || fail 'sha256sum fehlt'
  command -v systemctl >/dev/null || fail 'systemd fehlt'

  local tag
  tag="$(resolve_tag "$VERSION")"
  [[ -n "$tag" && "$tag" != "null" ]] || fail 'keine Release-Version gefunden'

  local releaseBase="https://github.com/Matlord93/webinterface/releases/download/${tag}"
  local targetBinary="${INSTALL_DIR}/easywi-agent"
  local archSuffix
  archSuffix="$(resolve_arch_suffix)"

  mkdir -p "$INSTALL_DIR" "$(dirname "$CONFIG_PATH")" /var/lib/easywi-agent
  local tempDir
  tempDir="$(mktemp -d)"
  trap 'rm -rf "$tempDir"' EXIT

  local checksumsFile="$tempDir/checksums.sha256"

  log "Lade Agent ${tag} herunter"
  download_first_release_asset "$releaseBase" "$checksumsFile" \
    checksums.sha256 \
    checksums-agent-linux.txt \
    checksums-agent.txt >/dev/null
  local downloadedBinary
  downloadedBinary="$(resolve_agent_asset "$releaseBase" "$tempDir" "$checksumsFile" "$archSuffix")"

  if [[ -f "$targetBinary" && ! -L "$targetBinary" ]] && cmp -s "$downloadedBinary" "$targetBinary"; then
    chmod 0755 -- "$targetBinary"
    log "Binary bereits aktuell (${tag}), Rechte auf 0755 gesetzt"
  else
    local stagedBinary
    stagedBinary="$(mktemp "${targetBinary}.XXXXXX")"
    if ! install -m 0755 -- "$downloadedBinary" "$stagedBinary" || ! mv -fT -- "$stagedBinary" "$targetBinary"; then
      rm -f -- "$stagedBinary"
      fail "Agent-Binary konnte nicht installiert werden: $targetBinary"
    fi
    log "Binary aktualisiert: $targetBinary"
  fi

  # Install musicbot and bridge binaries (linux amd64 only; non-fatal if missing from release)
  if [[ "$archSuffix" == "amd64" ]]; then
    install_single_binary "$releaseBase" "$checksumsFile" \
      "easywi-musicbot-linux-amd64" "${INSTALL_DIR}/easywi-musicbot" "$tempDir" || true
    install_single_binary "$releaseBase" "$checksumsFile" \
      "easywi-teamspeak-bridge-linux-amd64" "${INSTALL_DIR}/easywi-teamspeak-bridge" "$tempDir" || true
  fi

  if [[ ! -f "$CONFIG_PATH" ]]; then
    cat >"$CONFIG_PATH" <<'CONF'
# agent_id=node-xxxx
# shared_secret=<secret>
control_listen=127.0.0.1:7443
service_listen=127.0.0.1:7456
CONF
    chmod 600 "$CONFIG_PATH"
    log "Neue Konfiguration angelegt: $CONFIG_PATH"
  else
    log "Bestehende Konfiguration beibehalten: $CONFIG_PATH"
  fi

  write_systemd_unit "$targetBinary"

  if systemctl is-enabled --quiet easywi-agent.service 2>/dev/null; then
    systemctl restart easywi-agent.service
    log 'Service neu gestartet.'
  else
    systemctl enable --now easywi-agent.service
    log 'Service aktiviert und gestartet.'
  fi

  log "Agent ${tag} installiert"
}

main "$@"
