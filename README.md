# 工廠 ERP

以採購、收料、驗收及各倉子件庫存為基礎，新增原料配方、製令、領料與退料。適用於單公司及多人作業，使用繁體中文及新台幣。

## 啟動本機站點

將 `sme-inventory` 放在 `dc_docker` 旁邊。以下指令從 `dc_docker` 執行。第一次設定請先啟動 Docker Desktop。

```bash
./bin/dev init
cp ../sme-inventory/dc-docker.env.example projects/sme-inventory.env
cp ../sme-inventory/.env.example ../sme-inventory/.env
```

在兩份新設定檔填入同一組專用的 `DB_PASSWORD`。如有連接埠衝突，更新站點設定。依照 [dc_docker 開發指南](../dc_docker/README.md) 信任本機 CA。

```bash
./bin/dev tls
./bin/dev infra up --force-recreate proxy
./bin/dev sme-inventory db
./bin/dev sme-inventory build
./bin/dev sme-inventory composer install --no-interaction
./bin/dev sme-inventory artisan key:generate
./bin/dev sme-inventory artisan migrate --seed
./bin/dev sme-inventory artisan filament:upgrade
./bin/dev sme-inventory npm ci
./bin/dev sme-inventory npm run build
./bin/dev sme-inventory up
```

建立第一位管理員時，指令會提示輸入姓名與密碼。密碼至少 6 個字元。已安裝過的站點從帳號管理新增使用者並指派角色。

```bash
./bin/dev sme-inventory artisan inventory:first-admin admin@example.test
```

開啟 [後台登入](https://sme-inventory.localhost:8443/admin/login)。管理員可用「設定 → 帳號管理」指派採購、領料、倉管或主管。需要操作單據的管理員請兼任對應角色。

## 試走採購、收料與驗收入庫

在本機建立一位同時具有採購、領料、倉管與主管角色的示範操作者。將以下電子郵件換成該帳號。

```bash
./bin/dev sme-inventory artisan inventory:demo operator@example.test
```

示範資料將 `DEMO-BOLT-001` 的兩批收料 8 盒及 12 盒整單驗收入庫，再依製令領料 12 盒。預設倉期初為 30 盒，操作後現有庫存為 38 盒。採購單已履約，製令已發料 12 盒。

### 採購、收料與驗收

1. 採購選擇供應商，建立含品項、數量與單價的採購單。存檔後即為「待履約」。
2. 倉管從採購單建立收料單，只填本次合格品的實收數量。確認後，採購會收到後台通知。若訂 100 件、實收 110 件，請手動分成一般收料 100 件及超量 10 件；超量預設為贈品，最終處理方式由採購驗收時決定。一般收料以剩餘應交量為上限，並扣除先前已確認待驗的一般數量。收料不指定倉庫，亦不增加正式庫存。
3. 採購從「採購 → 驗收單」選擇採購單，再選入至少一張收料單，可追加其他符合條件的收料單。選入收料單的全部可處理明細須一併處理，未選的收料單留待下次。每筆入庫明細指定一個倉庫，超量明細可選贈品、調整採購單數量、另補單或退料。待驗收數量可在「庫存查詢 → 待驗收庫存」查看。首次使用請由主管或管理員在「庫存 → 倉別」建立倉庫。
4. 確認驗收後，系統依明細入庫，更新採購履約量。另補單會自動建立新採購單及關聯驗收單，當次完成入庫；退料只記錄處理結果，不入庫。主管可填寫原因並沖銷驗收，退回自身過帳及數量調整。補單驗收可獨立沖銷，保留補單關聯供重新驗收，原驗收沖銷不連帶撤回補單入庫。

超量交貨依供應商的實際請款方式處理。以下沿用原單價 100 元、訂 100 件、實收 110 件的例子。

| 採購選擇 | 入庫與履約結果 |
| --- | --- |
| 贈品 | 100 件計入履約，10 件以零元入庫。採購金額為 10,000 元，同倉合計入庫 110 件，平均驗收入庫單價約 90.91 元。 |
| 調整採購單數量 | 驗收時按原價追加 10 件，系統記錄變更前後的數量及金額。原單共 110 件、11,000 元。 |
| 另補單 | 原單驗收 100 件，同次自動建立 10 件的補單及補單驗收，引用原收料明細入庫，不重複收料。兩張採購單各自履約，原驗收保留補單連結，庫存合計只增加 110 件。 |
| 退料 | 超量 10 件記錄為已處理，不指定倉庫、不入庫、不計履約。原單 100 件依正常流程驗收入庫。全部明細都是退料時也能完成驗收。 |

## 製令、領料與退料

1. 主管在「生產」維護製作產品與每件原料配方，建立製令並確認。製令保存當時用料快照，之後修改配方不影響原製令。
2. 領料人員建立領料單，可引用已確認製令或直接填子件。每筆指定倉庫，允許追加子件及超過預計用量。送出申請不預留庫存。
3. 倉管核對後整張確認發料，系統重新檢查各倉庫存並扣料。任一筆不足便整張阻擋。內容有誤時填原因退回，領料者修改後重送。
4. 剩料引用原發料明細申請退料，累計不得超過已發量。倉管確認後回補原發料倉庫，更新製令淨領料量。
5. 主管查看預計、已領、待發申請與退料量，決定製令結案。領料者僅能查看自己的領退料單，倉管與主管可查看全部。本期不包含成品入庫。
6. 主管可填寫原因，整張沖銷已確認的領料或退料。沖銷領料會回補原倉庫，有有效退料時須先沖銷退料；沖銷退料會扣回原倉庫存，任一筆不足便整張阻擋。尚未確認的退料申請保留，原領料沖銷後不能再確認，應退回修改或取消。原單保留沖銷人員、時間及原因，不可重新確認，需要重新作業時建立新申請。領退料明細報表只計有效單據，庫存異動保留原異動及沖銷異動。

升級前先停止作業並核對舊銷售資料。清理命令預設只顯示筆數；執行後清除舊銷售、出貨與客戶資料，以鎖定餘額撤回舊出貨的淨異動，保留同時提交的其他庫存變動，保留帳號及採購資料，移除銷售角色指派並建立領料角色。不自動把帳號改派為領料角色。

```bash
./bin/dev sme-inventory artisan migrate --force
./bin/dev sme-inventory artisan inventory:retire-sales
./bin/dev sme-inventory artisan inventory:retire-sales --apply
```

## 執行測試

```bash
./bin/dev sme-inventory composer check-platform-reqs
./bin/dev sme-inventory artisan test
./bin/dev sme-inventory php vendor/bin/pint --dirty --format agent
```

SQLite 套件可驗證登入、權限、單據、報表與 CSV。要驗證 MySQL 的列鎖與併發結果，另建 `sme_inventory_test` 資料庫與同名帳號，將權限限於該測試庫。把 `.env.testing.example` 複製成 `.env.testing` 並填入測試帳號密碼。套件會重置該資料庫。

```bash
./bin/dev sme-inventory artisan key:generate --env=testing
./bin/dev sme-inventory php vendor/bin/phpunit --configuration phpunit.mysql.xml
```

## 部署與還原

正式站使用 PHP 8.5、MySQL 8.0 和 HTTPS。將網站根目錄指向 `public/`。用部署環境保存資料庫密碼、`APP_KEY` 和備份金鑰。在首次部署時產生 `APP_KEY`，後續部署沿用原金鑰。設定 `APP_ENV=production`、`APP_DEBUG=false`、正式 HTTPS `APP_URL` 與 `SESSION_SECURE_COOKIE=true`。若由反向代理終止 HTTPS，使用 Laravel 設定明確的受信任代理並確認轉發協定。

每次部署先保存舊版發行檔，再以應用專用資料庫帳號或備份帳號匯出 MySQL。一併保存該版本的環境設定與金鑰。

```bash
mysqldump --single-transaction --no-tablespaces --set-gtid-purged=OFF \
    -h "$DB_HOST" -u "$DB_BACKUP_USER" -p "$DB_DATABASE" > inventory-backup.sql
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
npm ci
npm run build
php artisan migrate --force
php artisan db:seed --force
php artisan filament:upgrade
php artisan optimize
```

由單倉升級時，遷移會將既有庫存、庫存單據和異動歸入「預設倉」。部署後登入後台，確認 HTTPS、靜態資源和庫存查詢，並核對預設倉的現有量。若要回復，先進入維護模式並保留失敗當下的資料庫快照。將部署前備份匯入獨立資料庫，讓上一版程式以原金鑰連入後核對，再切回上一版與還原後資料庫。

```bash
mysql -h "$RESTORE_HOST" -u "$RESTORE_USER" -p "$RESTORE_DATABASE" < inventory-backup.sql
```

驗證還原時，逐倉核對每個品號的現有量與該倉正反向異動加總。從入庫或領料明細點回來源單據，核對單號、倉別及處理進度。在測試環境用測試金鑰登入即可驗證資料庫，恢復正式運行時使用該正式站的原金鑰。
