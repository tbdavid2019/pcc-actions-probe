#!/usr/bin/env bash
set -euo pipefail

DATA_DIR="${1:-data}"
BRANCH="${2:-intel-latest}"
REMOTE="${3:-origin}"
INTEL_DIR="${DATA_DIR%/}/intel"

if [ ! -f "${INTEL_DIR}/summary.json" ]; then
  echo "Error: ${INTEL_DIR}/summary.json not found. Run build_intel.php first." >&2
  exit 1
fi

REMOTE_URL="$(git remote get-url "${REMOTE}")"
WORK_DIR="$(mktemp -d)"
trap 'rm -rf "${WORK_DIR}"' EXIT

mkdir -p "${WORK_DIR}/data"
cp -a "${INTEL_DIR}" "${WORK_DIR}/data/intel"

cat > "${WORK_DIR}/README.md" <<'EOF'
# pcc-actions-probe (`intel-latest` orphan branch)

此分支僅保存最新一份由 `main` 原始標案資料（`data/tenders/`）建置出的廠商勝率與競標情報分片索引（`data/intel/`），每次更新皆以單一 orphan commit 覆寫，避免二進位 `.json.gz` 重複提交撐大 `main` 分支歷史。
EOF

git -C "${WORK_DIR}" init -b "${BRANCH}" >/dev/null
git -C "${WORK_DIR}" config user.email "github-actions[bot]@users.noreply.github.com"
git -C "${WORK_DIR}" config user.name "github-actions[bot]"

while IFS= read -r line; do
  key="${line%% *}"
  val="${line#* }"
  [ -n "${key}" ] && git -C "${WORK_DIR}" config --add "${key}" "${val}"
done < <(git config --local --get-regexp '^(http|credential|url)\.' 2>/dev/null || true)

git -C "${WORK_DIR}" add -A
git -C "${WORK_DIR}" commit -q -m "Update intel shards snapshot ($(date -u +%Y-%m-%dT%H:%M:%SZ)) [skip ci]"
git -C "${WORK_DIR}" remote add origin "${REMOTE_URL}"
git -C "${WORK_DIR}" push --force origin "HEAD:${BRANCH}"
echo "Published ${INTEL_DIR} -> ${REMOTE}:${BRANCH}"
