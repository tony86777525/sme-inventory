# 中小企業進銷存管理系統

以採購單和銷售訂單追蹤分批入庫、分批出貨、未交量與庫存異動。適用於單公司、多人與單倉，使用繁體中文及新台幣。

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

開啟 [後台登入](https://sme-inventory.localhost:8443/admin/login)。管理員可用「設定 → 帳號管理」指派採購、業務、倉管或主管。需要操作單據的管理員請兼任對應角色。

## 試走分批收出貨

在本機建立一位同時具有採購、業務、倉管與主管角色的示範操作者。將以下電子郵件換成該帳號。

```bash
./bin/dev sme-inventory artisan inventory:demo operator@example.test
```

庫存查詢的 `DEMO-BOLT-001` 顯示 26 盒。進入來源訂單可查到已入 8 盒、未入 12 盒，以及已出 12 盒、未出 8 盒。

1. 倉管從採購單詳情按「建立收料單」，填寫本批實收數量並儲存草稿。
2. 倉管按「確認收料單」，單據進入「待過帳」。庫存與未交量維持原值。
3. 業務進入「採購 → 驗收單」，按「新增驗收單」，選擇待過帳收料單。逐項比對採購量、已入庫量、入庫前未交量與本次實收量，再按「確認驗收入庫」。系統確認後更新庫存，並保留驗收當下的數量及來源單號。
4. 若核對期間數量有變動，系統要求重新比對。若超過未交量或來源已失效，收料單回到草稿，可交倉管更正並重新確認。

仍有剩餘量時，從來源訂單處理下一批。出貨由倉管建單及過帳。若訂單已結清，倉管或主管可作廢尚未過帳的收料單。 [各部門操作流程與業主確認](tutorial/進銷存各部門操作流程與業主確認.pdf)

## 執行測試

```bash
./bin/dev sme-inventory composer check-platform-reqs
./bin/dev sme-inventory artisan test
./bin/dev sme-inventory php vendor/bin/pint --test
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

部署後登入後台，確認 HTTPS、靜態資源和庫存查詢。若要回復，先進入維護模式並保留失敗當下的資料庫快照。將部署前備份匯入獨立資料庫，讓上一版程式以原金鑰連入後核對，再切回上一版與還原後資料庫。

```bash
mysql -h "$RESTORE_HOST" -u "$RESTORE_USER" -p "$RESTORE_DATABASE" < inventory-backup.sql
```

驗證還原時，每個品號的現有量應等於其正反向異動加總。從入庫或出貨明細點回來源訂單，核對單號、已處理量和未交量。在測試環境用測試金鑰登入即可驗證資料庫，恢復正式運行時使用該正式站的原金鑰。
