# pcc-actions-probe

仿照 `taiwan-company-network` 的 GitHub Actions 自動累積架構，每天定時以 **PHP 8.6** 抓取中華民國政府電子採購網（`web.pcc.gov.tw`）列表與標案摘要，並自動累積寫回 `data/` 目錄（無須 PostgreSQL 或 Elasticsearch），直接複用 [`openfunltd/pcc.g0v.ronny.tw`](https://github.com/openfunltd/pcc.g0v.ronny.tw) 的 `Parser` 與 `EntityData`。

> **設計原則（禮貌實測、絕不繞過驗證碼）**
> - 預設每筆間隔 `2000 ms`，使用 Firefox User-Agent（採購網會封鎖 Chrome UA）。
> - **不包含任何驗證碼破解／繞過邏輯**：直連模式遇到驗證碼或 WAF 封鎖只做分類統計，連續觸發 5 次（可調）即自動中止並保存已抓到的資料。
> - 已於 `scripts/probe_lib.php` 改用非互動連結解析，避開上游 `parse_list_np()` 遇到未知連結呼叫 `readline()` 卡死 CI 的問題。

## 每日自動排程與資料夾結構（`data/`）

- **每日排程**：每天台北時間 **06:00**（`cron: '0 22 * * *'`）自動執行，檢查最近 **3 個日曆日**（自動涵蓋週末、補班日與遲延更新公告），將原始標案資料（`data/tenders/`、`data/lists/`、`data/manifest.json`）commit 回 `main` 分支，並將廠商勝率與競標情報分片索引（`data/intel/`）單獨發布至單一 commit 的 **`intel-latest` orphan branch**（防止二進位 `.json.gz` 重複提交撐大 `.git` 歷史）。
- **增量續抓**：已存在於 `data/tenders/YYYY/YYYYMMDD.jsonl.gz` 的標案會自動跳過，只補抓缺漏筆數。

```text
main 分支（append-only 原始日資料，成長極慢）：
data/
  manifest.json                  # 總索引：已累積天數、每日列表數與已解析筆數
  lists/
    YYYY/
      YYYYMMDD.json.gz           # 每日刊登／不刊登公告連結清單快照（100% 來自 web.pcc.gov.tw）
  tenders/
    YYYY/
      YYYYMMDD.jsonl.gz          # 每日累積之標案摘要（NDJSON + gzip）

intel-latest 分支（每次重建覆寫為單一 orphan commit）：
data/intel/
  summary.json                   # 資料覆蓋區間與統計摘要
  search_index.json.gz           # 全廠商搜尋索引與排行榜
  open_tenders.json.gz           # 近期未決標招標公告清單
  by_id/<00..99|other>.json.gz   # 按 8 碼統編前兩碼分片之勝率與對手分析
```

## 兩種詳細資料來源模式（`source: auto`）

GitHub Actions 實測已確認：美國機房 Runner 直連 `web.pcc.gov.tw` 時，**每日列表頁 100% 暢通**，但詳細頁會在第 6 筆起觸發撲克牌驗證碼。因此提供無縫切換開關：

1. **有設定 `OPENFUN_API_TOKEN` Secret（推薦，每天幾秒抓完 4,000+ 筆）**：
   - 到 [data.openfun.tw](https://data.openfun.tw/user) 免費申請 API Token，放進 Repo Settings → Secrets → Actions 的 `OPENFUN_API_TOKEN`。
   - workflow 仍會從 `web.pcc.gov.tw` 直抓每日完整列表至 `data/lists/`，再透過 `pcc-api.openfun.app/api/listbydate` 一次補齊當天全部標案摘要寫入 `data/tenders/`。
2. **未設定 Secret（純直連官網）**：
   - 每天自動抓齊 100% 列表至 `data/lists/`，並以禮貌間隔抽取詳細頁（單 IP 遇驗證碼即停）；若有自備台灣 Proxy，可填入 `PCC_PROXY_URL` Secret。

## 手動觸發參數

進入 **Actions → Collect PCC Data → Run workflow**：
- `date`：指定單日（`YYYYMMDD`），留空則檢查最近幾個日曆日。
- `days`：留空 `date` 時檢查幾個日曆日（預設 `3`）。
- `source`：`auto`（預設）、`direct` 或 `openfun`。
- `sample_limit`：直連模式每次最多抓幾筆新詳細頁（預設 `50`；`0` 代表抓完所有待補筆數）。
- `sleep_ms` / `max_consecutive_stops`：請求間隔（預設 `2000` ms）與連續驗證碼／封鎖上限（預設 `5`）。

## 本機執行

需要 **PHP 8.3+**（GitHub Actions 使用最新 **PHP 8.6**，含 `curl`、`dom`、`mbstring`、`zlib` 擴充）：

```bash
# 執行離線單元測試
php scripts/test_local.php

# 檢查最近 3 天並存入 data/
php scripts/probe.php --days=3 --limit=10 --sleep-ms=2000
```

## 授權與原始資料聲明

- 本專案新增程式碼採用 **BSD-3-Clause** 授權。
- `upstream/` 內之 `Parser.php`、`Entity.php`、`EntityData.php` 來自 [`openfunltd/pcc.g0v.ronny.tw`](https://github.com/openfunltd/pcc.g0v.ronny.tw)（依上游 README 以 BSD License 開放授權），詳見 `upstream/UPSTREAM.md`。
- 政府電子採購網公告資料受[中華民國政府電子採購網著作權聲明](https://web.pcc.gov.tw/pis/main/pis/client/pssa/right.do)規範；本工具僅供技術可行性研究與測試，商業利用前請另行確認資料授權。
