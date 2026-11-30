# wp/（WordPress 自製程式）規則
- 只修改 `wp/plugins/site-content`、`wp/mu-plugins`、`wp/config`、`wp/tests`；WordPress 核心與第三方外掛不進 Git。
- REST namespace `site-content/v1`，每個 route 都要有實際檢查的 permission_callback。
- capability 遷移只處理本外掛擁有的能力，不刪其他外掛或管理員權限。
- 內容欄位以 `register_post_meta` 在 `includes/fields.php` 註冊（ADR-017，不用 ACF）：寫入權限走 `edit_post`、REST 只在 edit 情境回傳、受保護 meta、REST 寫入前驗證；編輯介面是 `assets/editor-fields.js`（WordPress 內附腳本，無建置步驟）。
