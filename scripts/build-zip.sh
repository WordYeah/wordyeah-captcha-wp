#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PLUGIN_SLUG="wordyeah-captcha"
DIST_DIR="${ROOT_DIR}/dist"
STAGE_DIR="$(mktemp -d)"
TARGET_DIR="${STAGE_DIR}/${PLUGIN_SLUG}"
ZIP_PATH="${DIST_DIR}/${PLUGIN_SLUG}.zip"

cleanup() {
    rm -rf "${STAGE_DIR}"
}
trap cleanup EXIT

mkdir -p "${DIST_DIR}" "${TARGET_DIR}"

# Whitelist copy of release files only
for f in wordyeah-captcha.php uninstall.php readme.txt LICENSE NOTICE PRIVACY.md SECURITY.md; do
    if [[ -f "${ROOT_DIR}/${f}" ]]; then
        cp "${ROOT_DIR}/${f}" "${TARGET_DIR}/"
    fi
done

cp -R "${ROOT_DIR}/src" "${TARGET_DIR}/src"
cp -R "${ROOT_DIR}/assets" "${TARGET_DIR}/assets"
if [[ -d "${ROOT_DIR}/languages" ]]; then
    cp -R "${ROOT_DIR}/languages" "${TARGET_DIR}/languages"
fi

# Strip any macOS metadata files
find "${TARGET_DIR}" -name ".DS_Store" -delete

rm -f "${ZIP_PATH}"
(
    cd "${STAGE_DIR}"
    zip -rq "${ZIP_PATH}" "${PLUGIN_SLUG}"
)

# Verify archive contains zero excluded paths
LISTING="$(unzip -Z1 "${ZIP_PATH}")"
if printf '%s\n' "${LISTING}" | grep -Eq '(^|/)(\.git|tests|scripts|dist|node_modules|vendor|\.DS_Store)(/|$)'; then
    echo "ERROR: Release ZIP contains forbidden paths!" >&2
    exit 1
fi

FILE_COUNT="$(printf '%s\n' "${LISTING}" | grep -v '/$' | wc -l | tr -d ' ')"
echo "Built ${ZIP_PATH} (${FILE_COUNT} files)"
