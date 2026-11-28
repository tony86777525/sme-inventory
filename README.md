# 中小企業進銷存管理系統

以採購單和銷售訂單追蹤分批收料、整單驗收入庫、分批出貨與各倉庫存。適用於單公司及多人作業，使用繁體中文及新台幣。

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

## 試走採購、收料與驗收入庫

在本機建立一位同時具有採購、業務、倉管與主管角色的示範操作者。將以下電子郵件換成該帳號。

```bash
./bin/dev sme-inventory artisan inventory:demo operator@example.test
```

示範資料將 `DEMO-BOLT-001` 的兩批收料 8 盒及 12 盒整單驗收入庫，再出貨 12 盒。預設倉期初為 30 盒，操作後現有庫存為 38 盒。採購單已履約，銷售訂單還有 8 盒待出貨。

要試走不同倉的收料，請由管理員或主管到「庫存 → 倉別」按「新增倉別」，填寫倉別代碼及名稱後啟用。

1. 採購建立並確認採購單。貨品先到時，先通知採購建單及確認，再由倉管收料。
2. 倉管從採購單詳情按「建立收料單」，選擇本批倉別並填寫實收數量。按「確認收料單」後，單據進入「待驗收」，庫存維持原量。同一張採購單可有多張收料單，各批可指定不同倉別。
3. 採購進入「採購 → 驗收單」，按「新增驗收單」並選擇採購單，核對各品項的訂購量、已收待驗量、尚未收到量及已入庫量。確認各批倉別後按「確認驗收入庫」。各品項收齊時，系統成立驗收單、將所有待驗批次一起過帳到各自的倉，並將採購單標為已履約。若核對期間有資料變動，重新核對後再確認。
4. 到「庫存查詢」依倉別核對入庫明細和庫存異動。若本次入庫有誤，由主管整張沖銷驗收單，各批回沖原倉。出貨、期初開帳及庫存調整也按單據的倉別過帳。

訂 20 盒時，第一批收 8 盒到一倉，確認收料後已收待驗為 8 盒，尚未收到為 12 盒，庫存沒有異動。第二批收 12 盒到另一倉後，整單驗收才在兩倉分別增加 8 盒及 12 盒。

- **短交確定不補貨。** 採購從原單按「調減訂購量」並填寫調減原因，然後依調整後的數量完成驗收。
- **取消待驗收料。** 確定這批貨品不入庫時，先作廢待驗收的收料單，再辦理採購單結清或作廢。
- **超量退回。** 倉管按原單剩餘可收量填寫收料單，將超出部分交回供應商，並在「退回超量備註」記錄退回數量與原因。
- **超量保留。** 採購從原單按「建立補單」。須付款時選「一般補單」並填單價，贈品選「零元贈品補單」，系統將單價及金額固定為零。確認補單後，由倉管另開收料單，再由採購對補單驗收。

[各部門操作流程與業主確認](tutorial/進銷存各部門操作流程與業主確認.pdf)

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

由單倉升級時，遷移會將既有庫存、庫存單據和異動歸入「預設倉」。部署後登入後台，確認 HTTPS、靜態資源和庫存查詢，並核對預設倉的現有量。若要回復，先進入維護模式並保留失敗當下的資料庫快照。將部署前備份匯入獨立資料庫，讓上一版程式以原金鑰連入後核對，再切回上一版與還原後資料庫。

```bash
mysql -h "$RESTORE_HOST" -u "$RESTORE_USER" -p "$RESTORE_DATABASE" < inventory-backup.sql
```

驗證還原時，逐倉核對每個品號的現有量與該倉正反向異動加總。從入庫或出貨明細點回來源訂單，核對單號、倉別及處理進度。在測試環境用測試金鑰登入即可驗證資料庫，恢復正式運行時使用該正式站的原金鑰。
