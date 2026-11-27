<?php
declare(strict_types=1);
require_once __DIR__ . '/../support.php';

const APP_ROOT = __DIR__ . '/..';
const MOBILE_SESSION_LIFETIME = 2592000;
require_once APP_ROOT . '/vendor/autoload.php';
require_once APP_ROOT . '/src/version.php';
$config = require APP_ROOT . '/config.php';
date_default_timezone_set($config['timezone']);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
umask(0007);

if (!is_dir($config['storage'])) mkdir($config['storage'], 0700, true);
foreach (['tenants', 'receipts', 'avatars'] as $dir) {
    $path = $config['storage'] . '/' . $dir;
    if (!is_dir($path)) mkdir($path, 0700, true);
}

function config(?string $key = null): mixed { global $config; return $key === null ? $config : ($config[$key] ?? null); }

function db(): PDO {
    static $pdo;
    if ($pdo instanceof PDO) return $pdo;
    $pdo = new PDO('sqlite:' . config('storage') . '/system.sqlite', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000');
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, name TEXT NOT NULL,
        email TEXT NOT NULL UNIQUE COLLATE NOCASE, password_hash TEXT NOT NULL,
        role TEXT NOT NULL DEFAULT 'user' CHECK(role IN ('user','admin')),
        status TEXT NOT NULL DEFAULT 'active' CHECK(status IN ('active','disabled')),
        currency TEXT NOT NULL DEFAULT 'GBP', two_factor_secret TEXT, two_factor_recovery TEXT,
        two_factor_enabled_at TEXT, last_login_at TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS audit_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, event TEXT NOT NULL, metadata TEXT,
        ip_hash TEXT, created_at TEXT NOT NULL, FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL
    );
    CREATE TABLE IF NOT EXISTS auth_attempts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, identifier_hash TEXT NOT NULL, success INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS mobile_unlock_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        selector TEXT NOT NULL UNIQUE,
        validator_hash TEXT NOT NULL,
        device_label TEXT,
        expires_at TEXT NOT NULL,
        last_used_at TEXT,
        created_at TEXT NOT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    );
    CREATE TABLE IF NOT EXISTS trusted_2fa_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        selector TEXT NOT NULL UNIQUE,
        validator_hash TEXT NOT NULL,
        expires_at TEXT NOT NULL,
        last_used_at TEXT,
        created_at TEXT NOT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    );
    CREATE TABLE IF NOT EXISTS password_reset_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        token_hash TEXT NOT NULL UNIQUE,
        expires_at TEXT NOT NULL,
        used_at TEXT,
        created_at TEXT NOT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    );
    CREATE INDEX IF NOT EXISTS idx_auth_attempts ON auth_attempts(identifier_hash, created_at);
    CREATE INDEX IF NOT EXISTS idx_mobile_unlock_user ON mobile_unlock_tokens(user_id, expires_at);
    CREATE INDEX IF NOT EXISTS idx_trusted_2fa_user ON trusted_2fa_tokens(user_id, expires_at);
    CREATE INDEX IF NOT EXISTS idx_password_reset_user ON password_reset_tokens(user_id, expires_at, used_at);");
    $columns=array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(),'name');
    $migrations=[
        'email_verified_at'=>'ALTER TABLE users ADD COLUMN email_verified_at TEXT',
        'email_verification_hash'=>'ALTER TABLE users ADD COLUMN email_verification_hash TEXT',
        'email_verification_expires_at'=>'ALTER TABLE users ADD COLUMN email_verification_expires_at TEXT',
        'email_verification_sent_at'=>'ALTER TABLE users ADD COLUMN email_verification_sent_at TEXT',
        'avatar_path'=>'ALTER TABLE users ADD COLUMN avatar_path TEXT',
        'mobile_biometric_enabled'=>'ALTER TABLE users ADD COLUMN mobile_biometric_enabled INTEGER NOT NULL DEFAULT 0'
    ];
    foreach($migrations as$column=>$sql)if(!in_array($column,$columns,true))$pdo->exec($sql);
    $pdo->exec("UPDATE users SET email_verified_at=created_at WHERE email_verified_at IS NULL AND email_verification_hash IS NULL");
    return $pdo;
}

function tenant_db(array|int $user): PDO {
    static $connections = [];
    $id = is_array($user) ? (int)$user['id'] : $user;
    $record = is_array($user) ? $user : user_by_id($id);
    if (!$record) throw new RuntimeException('User not found.');
    if (isset($connections[$id])) return $connections[$id];
    $path = config('storage') . '/tenants/' . preg_replace('/[^a-f0-9-]/i', '', $record['uuid']) . '.sqlite';
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    @chmod($path, 0660);
    $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000');
    $pdo->exec("CREATE TABLE IF NOT EXISTS categories (
        id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE COLLATE NOCASE,
        colour TEXT NOT NULL DEFAULT '#6366f1', icon TEXT NOT NULL DEFAULT 'tag', created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS expenses (
        id INTEGER PRIMARY KEY AUTOINCREMENT, amount_minor INTEGER NOT NULL CHECK(amount_minor > 0),
        currency TEXT NOT NULL, merchant TEXT NOT NULL, expense_date TEXT NOT NULL, category_id INTEGER,
        account TEXT, payment_method TEXT, status TEXT NOT NULL DEFAULT 'cleared' CHECK(status IN ('cleared','pending','reimbursable')),
        tags TEXT, notes TEXT, tax_deductible INTEGER NOT NULL DEFAULT 0, receipt_path TEXT,
        created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
        FOREIGN KEY(category_id) REFERENCES categories(id) ON DELETE SET NULL
    );
    CREATE INDEX IF NOT EXISTS idx_expenses_date ON expenses(expense_date DESC);
    CREATE INDEX IF NOT EXISTS idx_expenses_category ON expenses(category_id);
    CREATE TABLE IF NOT EXISTS budgets (
        id INTEGER PRIMARY KEY AUTOINCREMENT, category_id INTEGER, amount_minor INTEGER NOT NULL CHECK(amount_minor > 0),
        period TEXT NOT NULL DEFAULT 'monthly' CHECK(period IN ('monthly','yearly')), created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
        UNIQUE(category_id, period), FOREIGN KEY(category_id) REFERENCES categories(id) ON DELETE CASCADE
    );
    CREATE TABLE IF NOT EXISTS recurring_expenses (
        id INTEGER PRIMARY KEY AUTOINCREMENT, merchant TEXT NOT NULL, amount_minor INTEGER NOT NULL, currency TEXT NOT NULL,
        category_id INTEGER, frequency TEXT NOT NULL, next_due_date TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL, FOREIGN KEY(category_id) REFERENCES categories(id) ON DELETE SET NULL
    );
    CREATE TABLE IF NOT EXISTS loans (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        direction TEXT NOT NULL CHECK(direction IN ('lent','borrowed')),
        party_name TEXT NOT NULL,
        principal_minor INTEGER NOT NULL CHECK(principal_minor > 0),
        outstanding_minor INTEGER NOT NULL CHECK(outstanding_minor >= 0),
        currency TEXT NOT NULL,
        start_date TEXT NOT NULL,
        due_date TEXT,
        annual_interest_rate REAL NOT NULL DEFAULT 0 CHECK(annual_interest_rate >= 0),
        status TEXT NOT NULL DEFAULT 'active' CHECK(status IN ('active','settled','defaulted')),
        notes TEXT,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS idx_loans_status ON loans(status, direction);
    CREATE TABLE IF NOT EXISTS loan_transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        loan_id INTEGER NOT NULL,
        transaction_date TEXT NOT NULL,
        type TEXT NOT NULL CHECK(type IN ('opening','payment','writeoff','adjustment')),
        principal_minor INTEGER NOT NULL DEFAULT 0 CHECK(principal_minor >= 0),
        interest_minor INTEGER NOT NULL DEFAULT 0 CHECK(interest_minor >= 0),
        fee_minor INTEGER NOT NULL DEFAULT 0 CHECK(fee_minor >= 0),
        expense_id INTEGER,
        notes TEXT,
        created_at TEXT NOT NULL,
        FOREIGN KEY(loan_id) REFERENCES loans(id) ON DELETE CASCADE,
        FOREIGN KEY(expense_id) REFERENCES expenses(id) ON DELETE SET NULL
    );
    CREATE TABLE IF NOT EXISTS income (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        amount_minor INTEGER NOT NULL CHECK(amount_minor > 0),
        currency TEXT NOT NULL,
        source TEXT NOT NULL,
        income_date TEXT NOT NULL,
        account TEXT,
        notes TEXT,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS idx_income_date ON income(income_date DESC);
    CREATE TABLE IF NOT EXISTS asset_accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        type TEXT NOT NULL CHECK(type IN ('savings','investment')),
        provider TEXT,
        currency TEXT NOT NULL,
        notes TEXT,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS idx_asset_accounts_type ON asset_accounts(type);
    CREATE TABLE IF NOT EXISTS asset_transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        account_id INTEGER NOT NULL,
        transaction_date TEXT NOT NULL,
        type TEXT NOT NULL CHECK(type IN ('deposit','withdrawal','gain','loss','adjustment_up','adjustment_down')),
        amount_minor INTEGER NOT NULL CHECK(amount_minor > 0),
        notes TEXT,
        created_at TEXT NOT NULL,
        FOREIGN KEY(account_id) REFERENCES asset_accounts(id) ON DELETE CASCADE
    );");
    $expenseColumns=array_column($pdo->query('PRAGMA table_info(expenses)')->fetchAll(),'name');
    if(!in_array('recurring_id',$expenseColumns,true))$pdo->exec('ALTER TABLE expenses ADD COLUMN recurring_id INTEGER');
    $recurringColumns=array_column($pdo->query('PRAGMA table_info(recurring_expenses)')->fetchAll(),'name');
    $recurringMigrations=[
        'account'=>'ALTER TABLE recurring_expenses ADD COLUMN account TEXT',
        'account_id'=>'ALTER TABLE recurring_expenses ADD COLUMN account_id INTEGER',
        'payment_method'=>'ALTER TABLE recurring_expenses ADD COLUMN payment_method TEXT',
        'status'=>"ALTER TABLE recurring_expenses ADD COLUMN status TEXT NOT NULL DEFAULT 'cleared'",
        'tags'=>'ALTER TABLE recurring_expenses ADD COLUMN tags TEXT',
        'notes'=>'ALTER TABLE recurring_expenses ADD COLUMN notes TEXT',
        'tax_deductible'=>'ALTER TABLE recurring_expenses ADD COLUMN tax_deductible INTEGER NOT NULL DEFAULT 0',
        'anchor_day'=>'ALTER TABLE recurring_expenses ADD COLUMN anchor_day INTEGER',
        'updated_at'=>'ALTER TABLE recurring_expenses ADD COLUMN updated_at TEXT'
    ];
    foreach($recurringMigrations as$column=>$sql)if(!in_array($column,$recurringColumns,true))$pdo->exec($sql);
    $expenseColumns=array_column($pdo->query('PRAGMA table_info(expenses)')->fetchAll(),'name');
    if(!in_array('account_id',$expenseColumns,true))$pdo->exec('ALTER TABLE expenses ADD COLUMN account_id INTEGER');
    if(!in_array('import_hash',$expenseColumns,true))$pdo->exec('ALTER TABLE expenses ADD COLUMN import_hash TEXT');
    $incomeColumns=array_column($pdo->query('PRAGMA table_info(income)')->fetchAll(),'name');
    if(!in_array('account_id',$incomeColumns,true))$pdo->exec('ALTER TABLE income ADD COLUMN account_id INTEGER');
    if(!in_array('recurring_income_id',$incomeColumns,true))$pdo->exec('ALTER TABLE income ADD COLUMN recurring_income_id INTEGER');
    if(!in_array('import_hash',$incomeColumns,true))$pdo->exec('ALTER TABLE income ADD COLUMN import_hash TEXT');
    $budgetColumns=array_column($pdo->query('PRAGMA table_info(budgets)')->fetchAll(),'name');
    if(!in_array('rollover',$budgetColumns,true))$pdo->exec('ALTER TABLE budgets ADD COLUMN rollover INTEGER NOT NULL DEFAULT 0');
    $pdo->exec("CREATE TABLE IF NOT EXISTS financial_accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT NOT NULL,type TEXT NOT NULL CHECK(type IN ('checking','savings','cash','credit_card')),
        currency TEXT NOT NULL,opening_balance_minor INTEGER NOT NULL DEFAULT 0,opening_date TEXT NOT NULL,active INTEGER NOT NULL DEFAULT 1,
        notes TEXT,created_at TEXT NOT NULL,updated_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS account_adjustments (id INTEGER PRIMARY KEY AUTOINCREMENT,account_id INTEGER NOT NULL,adjustment_date TEXT NOT NULL,amount_minor INTEGER NOT NULL,notes TEXT,created_at TEXT NOT NULL,FOREIGN KEY(account_id) REFERENCES financial_accounts(id) ON DELETE CASCADE);
    CREATE TABLE IF NOT EXISTS account_transfers (id INTEGER PRIMARY KEY AUTOINCREMENT,from_account_id INTEGER NOT NULL,to_account_id INTEGER NOT NULL,amount_minor INTEGER NOT NULL CHECK(amount_minor>0),transfer_date TEXT NOT NULL,notes TEXT,created_at TEXT NOT NULL,FOREIGN KEY(from_account_id) REFERENCES financial_accounts(id) ON DELETE CASCADE,FOREIGN KEY(to_account_id) REFERENCES financial_accounts(id) ON DELETE CASCADE);
    CREATE TABLE IF NOT EXISTS category_rules (id INTEGER PRIMARY KEY AUTOINCREMENT,pattern TEXT NOT NULL UNIQUE COLLATE NOCASE,category_id INTEGER NOT NULL,priority INTEGER NOT NULL DEFAULT 100,created_at TEXT NOT NULL,FOREIGN KEY(category_id) REFERENCES categories(id) ON DELETE CASCADE);
    CREATE TABLE IF NOT EXISTS recurring_income (id INTEGER PRIMARY KEY AUTOINCREMENT,source TEXT NOT NULL,amount_minor INTEGER NOT NULL,currency TEXT NOT NULL,account_id INTEGER,frequency TEXT NOT NULL CHECK(frequency IN ('weekly','monthly')),next_due_date TEXT NOT NULL,anchor_day INTEGER,notes TEXT,active INTEGER NOT NULL DEFAULT 1,created_at TEXT NOT NULL,updated_at TEXT NOT NULL,FOREIGN KEY(account_id) REFERENCES financial_accounts(id) ON DELETE SET NULL);
    CREATE TABLE IF NOT EXISTS sinking_funds (id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT NOT NULL,target_minor INTEGER NOT NULL CHECK(target_minor>0),saved_minor INTEGER NOT NULL DEFAULT 0 CHECK(saved_minor>=0),target_date TEXT,currency TEXT NOT NULL,created_at TEXT NOT NULL,updated_at TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS fx_rates (currency TEXT PRIMARY KEY,rate_to_base REAL NOT NULL CHECK(rate_to_base>0),updated_at TEXT NOT NULL);
    CREATE UNIQUE INDEX IF NOT EXISTS idx_expenses_import_hash ON expenses(import_hash) WHERE import_hash IS NOT NULL;
    CREATE UNIQUE INDEX IF NOT EXISTS idx_income_import_hash ON income(import_hash) WHERE import_hash IS NOT NULL;
    CREATE UNIQUE INDEX IF NOT EXISTS idx_income_recurring_due ON income(recurring_income_id,income_date) WHERE recurring_income_id IS NOT NULL;
    CREATE INDEX IF NOT EXISTS idx_transfers_date ON account_transfers(transfer_date);
    CREATE INDEX IF NOT EXISTS idx_adjustments_account ON account_adjustments(account_id,adjustment_date);");
    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_expenses_recurring_due ON expenses(recurring_id,expense_date) WHERE recurring_id IS NOT NULL;
        CREATE INDEX IF NOT EXISTS idx_recurring_due ON recurring_expenses(active,next_due_date);
        CREATE INDEX IF NOT EXISTS idx_loan_transactions_loan ON loan_transactions(loan_id,transaction_date DESC);
        CREATE INDEX IF NOT EXISTS idx_loan_transactions_expense ON loan_transactions(expense_id) WHERE expense_id IS NOT NULL;
        CREATE INDEX IF NOT EXISTS idx_asset_transactions_account ON asset_transactions(account_id,transaction_date DESC);
        CREATE TABLE IF NOT EXISTS app_migrations (name TEXT PRIMARY KEY, applied_at TEXT NOT NULL)");
    if(!$pdo->query("SELECT 1 FROM app_migrations WHERE name='expense_links_are_repayments_v1'")->fetchColumn()){
        $links=$pdo->query("SELECT loan_id,SUM(principal_minor) total FROM loan_transactions WHERE type='adjustment' AND expense_id IS NOT NULL GROUP BY loan_id")->fetchAll();
        $pdo->beginTransaction();
        try{
            foreach($links as$link){$amount=(int)$link['total'];$pdo->prepare("UPDATE loans SET principal_minor=MAX(1,principal_minor-?),outstanding_minor=MAX(0,outstanding_minor-?),status=CASE WHEN MAX(0,outstanding_minor-?)=0 THEN 'settled' ELSE status END,updated_at=? WHERE id=?")->execute([$amount,$amount*2,$amount*2,now(),$link['loan_id']]);}
            $pdo->exec("UPDATE loan_transactions SET type='payment',notes='Expense repayment: ' || COALESCE(notes,'') WHERE type='adjustment' AND expense_id IS NOT NULL");
            $pdo->prepare('INSERT INTO app_migrations(name,applied_at) VALUES(?,?)')->execute(['expense_links_are_repayments_v1',now()]);$pdo->commit();
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
    }
    if ((int)$pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn() === 0) {
        $stmt = $pdo->prepare('INSERT INTO categories(name, colour, icon, created_at) VALUES(?,?,?,?)');
        foreach ([['Housing','#8b5cf6','home'],['Food & dining','#f97316','utensils'],['Transport','#0ea5e9','car'],['Shopping','#ec4899','bag'],['Bills & utilities','#eab308','zap'],['Health','#10b981','heart'],['Entertainment','#6366f1','film'],['Travel','#14b8a6','plane'],['Education','#3b82f6','book'],['Loan costs','#e11d48','landmark'],['Other','#64748b','tag']] as $category) $stmt->execute([...$category, now()]);
    }
    materialize_recurring_expenses($pdo);materialize_recurring_income($pdo);
    return $connections[$id] = $pdo;
}

function now(): string { return gmdate('Y-m-d H:i:s'); }
function e(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function url(string $path = ''): string { return '/' . ltrim($path, '/'); }
function redirect(string $path): never { header('Location: ' . url($path), true, 303); exit; }
function request_path(): string { $path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)?:'/'; return '/' . trim($path,'/'); }
function is_post(): bool { return ($_SERVER['REQUEST_METHOD']??'GET')==='POST'; }

function session_boot(): void {
    if (session_status()===PHP_SESSION_ACTIVE) return;
    ini_set('session.gc_maxlifetime',(string)MOBILE_SESSION_LIFETIME);
    ini_set('session.cookie_lifetime',(string)MOBILE_SESSION_LIFETIME);
    $forwardedProto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    $cfVisitor = (string)($_SERVER['HTTP_CF_VISITOR'] ?? '');
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || $forwardedProto === 'https'
        || str_contains($cfVisitor, '"scheme":"https"');
    session_name(config('session_name'));
    session_set_cookie_params(['lifetime'=>MOBILE_SESSION_LIFETIME,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Strict']);
    session_start();
}
session_boot();

function csrf_token(): string { if(empty($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(32));return $_SESSION['csrf']; }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="'.e(csrf_token()).'">'; }
function verify_csrf(): void { if(!hash_equals($_SESSION['csrf']??'',(string)($_POST['csrf']??'')))abort(419,'Your session expired. Please try again.'); }
function flash(string $type,string $message): void { $_SESSION['flashes'][]=[$type,$message]; }
function take_flashes(): array { $items=$_SESSION['flashes']??[];unset($_SESSION['flashes']);return $items; }
function old(string $key,mixed $default=''): mixed { return $_SESSION['old'][$key]??$default; }
function stash_old(): void {
    $data = $_POST;
    foreach (['password','password_confirmation','current_password','code','csrf','captured_receipt_data'] as $sensitive) unset($data[$sensitive]);
    $_SESSION['old'] = array_map(fn($v) => is_string($v) ? trim($v) : '', $data);
}
function clear_old(): void { unset($_SESSION['old']); }

function current_user(bool $refresh=false): ?array {
    static $cached=false;if($refresh)$cached=false;if($cached!==false)return $cached;
    if(empty($_SESSION['user_id']))return $cached=null;$cached=user_by_id((int)$_SESSION['user_id']);
    if(!$cached||$cached['status']!=='active'){logout_user();return $cached=null;}return $cached;
}
function user_by_id(int $id): ?array { $s=db()->prepare('SELECT * FROM users WHERE id=?');$s->execute([$id]);return $s->fetch()?:null; }
function require_auth(): array { $u=current_user();if(!$u){$_SESSION['intended']=request_path();redirect('/login');}return $u; }
function require_guest(): void { if(current_user())redirect('/dashboard'); }
function require_admin(): array { $u=require_auth();if($u['role']!=='admin')abort(403,'Administrator access required.');return $u; }
function login_user(array $user,bool $mobileTrusted=false): void { session_regenerate_id(true);$_SESSION['user_id']=(int)$user['id'];unset($_SESSION['pending_2fa'],$_SESSION['pending_mobile_app_login'],$_SESSION['pending_verification_email'],$_SESSION['verification_mail_message']);db()->prepare('UPDATE users SET last_login_at=?,updated_at=? WHERE id=?')->execute([now(),now(),$user['id']]);if($mobileTrusted)issue_mobile_unlock_token($user);audit('auth.login',$mobileTrusted?['mobile_app'=>true]:[],(int)$user['id']); }
function logout_user(): void { revoke_current_mobile_unlock_token();unset($_SESSION['user_id'],$_SESSION['pending_2fa'],$_SESSION['pending_mobile_app_login']);session_regenerate_id(true); }

function is_mobile_app_request(): bool { return !empty($_POST['is_mobile_app'])||!empty($_GET['mobile_app'])||str_contains((string)($_SERVER['HTTP_USER_AGENT']??''),'com.myname.helios'); }
function mobile_unlock_cookie_options(int $expires): array {
    $forwardedProto=strtolower(trim(explode(',',(string)($_SERVER['HTTP_X_FORWARDED_PROTO']??''))[0]));$secure=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')||$forwardedProto==='https'||str_contains((string)($_SERVER['HTTP_CF_VISITOR']??''),'"scheme":"https"');
    return ['expires'=>$expires,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Strict'];
}
function set_mobile_unlock_cookie(string $selector,string $validator,int $expires): void { setcookie('helios_mobile_unlock',$selector.':'.$validator,mobile_unlock_cookie_options($expires)); }
function clear_mobile_unlock_cookie(): void { setcookie('helios_mobile_unlock','',mobile_unlock_cookie_options(time()-3600)); }
function trusted_2fa_cookie_options(int $expires): array { return mobile_unlock_cookie_options($expires); }
function clear_trusted_2fa_cookie(): void { setcookie('helios_trusted_2fa','',trusted_2fa_cookie_options(time()-3600)); }
function issue_trusted_2fa_token(array $user): void {
    $selector=bin2hex(random_bytes(9));$validator=bin2hex(random_bytes(32));$expires=time()+60*60*24*21;
    db()->prepare('INSERT INTO trusted_2fa_tokens(user_id,selector,validator_hash,expires_at,created_at) VALUES(?,?,?,?,?)')->execute([(int)$user['id'],hash('sha256',$selector),hash('sha256',$validator),gmdate('Y-m-d H:i:s',$expires),now()]);
    db()->prepare('DELETE FROM trusted_2fa_tokens WHERE user_id=? AND id NOT IN (SELECT id FROM trusted_2fa_tokens WHERE user_id=? ORDER BY created_at DESC LIMIT 5)')->execute([$user['id'],$user['id']]);
    setcookie('helios_trusted_2fa',$selector.':'.$validator,trusted_2fa_cookie_options($expires));
}
function trusted_2fa_valid(array $user): bool {
    $cookie=(string)($_COOKIE['helios_trusted_2fa']??'');if(!str_contains($cookie,':'))return false;[$selector,$validator]=explode(':',$cookie,2);
    if(!preg_match('/^[a-f0-9]{18}$/',$selector)||!preg_match('/^[a-f0-9]{64}$/',$validator))return false;
    db()->prepare('DELETE FROM trusted_2fa_tokens WHERE expires_at<=?')->execute([now()]);
    $s=db()->prepare('SELECT * FROM trusted_2fa_tokens WHERE selector=? AND expires_at>?');$s->execute([hash('sha256',$selector),now()]);$token=$s->fetch();
    if(!$token||(int)$token['user_id']!==(int)$user['id']||!hash_equals((string)$token['validator_hash'],hash('sha256',$validator))){clear_trusted_2fa_cookie();return false;}
    db()->prepare('UPDATE trusted_2fa_tokens SET last_used_at=? WHERE id=?')->execute([now(),$token['id']]);return true;
}
function revoke_trusted_2fa_tokens(int $userId): void { db()->prepare('DELETE FROM trusted_2fa_tokens WHERE user_id=?')->execute([$userId]);$current=current_user();if(!$current||(int)$current['id']===$userId)clear_trusted_2fa_cookie(); }
function issue_mobile_unlock_token(array $user): void {
    if((int)($user['mobile_biometric_enabled']??0)!==1)db()->prepare('UPDATE users SET mobile_biometric_enabled=1,updated_at=? WHERE id=?')->execute([now(),$user['id']]);
    $selector=bin2hex(random_bytes(9));$validator=bin2hex(random_bytes(32));$expires=time()+60*60*24*30;
    db()->prepare('INSERT INTO mobile_unlock_tokens(user_id,selector,validator_hash,device_label,expires_at,created_at) VALUES(?,?,?,?,?,?)')->execute([(int)$user['id'],hash('sha256',$selector),hash('sha256',$validator),substr((string)($_SERVER['HTTP_USER_AGENT']??'Helios Android'),0,160),gmdate('Y-m-d H:i:s',$expires),now()]);
    db()->prepare('DELETE FROM mobile_unlock_tokens WHERE user_id=? AND id NOT IN (SELECT id FROM mobile_unlock_tokens WHERE user_id=? ORDER BY created_at DESC LIMIT 5)')->execute([$user['id'],$user['id']]);
    set_mobile_unlock_cookie($selector,$validator,$expires);
}
function mobile_unlock_user(): ?array {
    $cookie=(string)($_COOKIE['helios_mobile_unlock']??'');if(!str_contains($cookie,':'))return null;[$selector,$validator]=explode(':',$cookie,2);
    if(!preg_match('/^[a-f0-9]{18}$/',$selector)||!preg_match('/^[a-f0-9]{64}$/',$validator))return null;
    db()->prepare('DELETE FROM mobile_unlock_tokens WHERE expires_at<=?')->execute([now()]);
    $s=db()->prepare("SELECT u.*,t.selector unlock_selector,t.validator_hash unlock_validator_hash FROM mobile_unlock_tokens t JOIN users u ON u.id=t.user_id WHERE t.selector=? AND t.expires_at>? AND u.status='active' AND u.email_verified_at IS NOT NULL");
    $s->execute([hash('sha256',$selector),now()]);$row=$s->fetch();
    if(!$row||!hash_equals((string)$row['unlock_validator_hash'],hash('sha256',$validator))||(int)($row['mobile_biometric_enabled']??0)!==1){clear_mobile_unlock_cookie();return null;}
    return $row;
}
function has_mobile_unlock_token(): bool { return mobile_unlock_user()!==null; }
function revoke_current_mobile_unlock_token(): void {
    $cookie=(string)($_COOKIE['helios_mobile_unlock']??'');if(str_contains($cookie,':')){[$selector]=explode(':',$cookie,2);if(preg_match('/^[a-f0-9]{18}$/',$selector))db()->prepare('DELETE FROM mobile_unlock_tokens WHERE selector=?')->execute([hash('sha256',$selector)]);}
    clear_mobile_unlock_cookie();
}
function mobile_unlock_response(): never {
    header('Content-Type: application/json');
    if(!is_post()||!hash_equals($_SESSION['csrf']??'',(string)($_POST['csrf']??''))){http_response_code(419);echo json_encode(['ok'=>false,'message'=>'Your session expired. Please sign in again.']);exit;}
    $user=mobile_unlock_user();if(!$user){http_response_code(403);echo json_encode(['ok'=>false,'message'=>'Mobile unlock is not available. Please sign in once with your password.']);exit;}
    session_regenerate_id(true);$_SESSION['user_id']=(int)$user['id'];db()->prepare('UPDATE mobile_unlock_tokens SET last_used_at=? WHERE selector=?')->execute([now(),(string)$user['unlock_selector']]);audit('auth.mobile_unlocked',[],(int)$user['id']);echo json_encode(['ok'=>true,'redirect'=>'/dashboard']);exit;
}
function mobile_biometric_login_response(): never {
    header('Content-Type: application/json');
    if(!is_post()||empty($_SESSION['pending_2fa'])){http_response_code(403);echo json_encode(['ok'=>false,'message'=>'No pending 2FA login.']);exit;}
    if(!hash_equals($_SESSION['csrf']??'',(string)($_POST['csrf']??''))){http_response_code(419);echo json_encode(['ok'=>false,'message'=>'Your session expired. Please sign in again.']);exit;}
    $user=user_by_id((int)$_SESSION['pending_2fa']);if(!$user||$user['status']!=='active'||empty($user['email_verified_at'])||empty($user['two_factor_enabled_at'])||(int)($user['mobile_biometric_enabled']??0)!==1){http_response_code(403);echo json_encode(['ok'=>false,'message'=>'Mobile fingerprint login is not enabled for this account.']);exit;}
    $to=$_SESSION['intended']??'/dashboard';unset($_SESSION['intended']);login_user($user,true);audit('auth.login_mobile_biometric',[],(int)$user['id']);echo json_encode(['ok'=>true,'redirect'=>$to]);exit;
}

function client_ip(): string { return $_SERVER['HTTP_CF_CONNECTING_IP']??$_SERVER['REMOTE_ADDR']??'unknown'; }
function ip_hash(): string { return hash_hmac('sha256',client_ip(),app_key()); }
function app_key(): string {
    static $key;if($key)return $key;$file=config('storage').'/app.key';
    if(!is_file($file)){$new=random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);file_put_contents($file,$new,LOCK_EX);chmod($file,0600);}
    $key=file_get_contents($file);if(strlen($key)!==SODIUM_CRYPTO_SECRETBOX_KEYBYTES)throw new RuntimeException('Invalid application key.');return $key;
}
function encrypt_secret(string $value): string { $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);return base64_encode($nonce.sodium_crypto_secretbox($value,$nonce,app_key())); }
function decrypt_secret(string $value): string { $raw=base64_decode($value,true);if($raw===false)return '';$nonce=substr($raw,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);return sodium_crypto_secretbox_open(substr($raw,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$nonce,app_key())?:''; }
function audit(string $event,array $metadata=[],?int $userId=null): void { $userId??=current_user()['id']??null;db()->prepare('INSERT INTO audit_log(user_id,event,metadata,ip_hash,created_at) VALUES(?,?,?,?,?)')->execute([$userId,$event,json_encode($metadata),ip_hash(),now()]); }
function auth_rate_key(string $identifier): string { return hash_hmac('sha256',strtolower(trim($identifier)).'|'.client_ip(),app_key()); }
function auth_is_limited(string $identifier): bool { $s=db()->prepare("SELECT COUNT(*) FROM auth_attempts WHERE identifier_hash=? AND success=0 AND created_at >= datetime('now','-15 minutes')");$s->execute([auth_rate_key($identifier)]);return (int)$s->fetchColumn()>=5; }
function auth_record(string $identifier,bool $success): void { db()->prepare('INSERT INTO auth_attempts(identifier_hash,success,created_at) VALUES(?,?,?)')->execute([auth_rate_key($identifier),$success?1:0,now()]);if(random_int(1,20)===1)db()->exec("DELETE FROM auth_attempts WHERE created_at < datetime('now','-1 day')"); }

function uuid(): string { $d=random_bytes(16);$d[6]=chr((ord($d[6])&0x0f)|0x40);$d[8]=chr((ord($d[8])&0x3f)|0x80);return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($d),4)); }
function valid_password(string $password): bool { return strlen($password)>=12&&preg_match('/[a-z]/',$password)&&preg_match('/[A-Z]/',$password)&&preg_match('/\d/',$password); }
function money(int $minor,string $currency='GBP'): string {
    $symbols=['GBP'=>'£','USD'=>'$','EUR'=>'€','CAD'=>'CA$','AUD'=>'A$'];$formatted=($minor<0?'-':'').($symbols[$currency]??($currency.' ')).number_format(abs($minor)/100,2);
    $path=request_path();return($path==='/wealth'||str_starts_with($path,'/wealth/')||$path==='/reports'||str_starts_with($path,'/reports/'))?private_value($formatted):$formatted;
}
function private_value(string $value): string { return '<button type="button" class="private-value" data-private-value aria-label="Reveal hidden financial value" title="Click to reveal"><span>'.e($value).'</span></button>'; }
function amount_to_minor(string $value): int { $normal=preg_replace('/[^0-9.\-]/','',$value);return is_numeric($normal)?(int)round((float)$normal*100):0; }
function valid_date(string $value): bool { $d=DateTimeImmutable::createFromFormat('!Y-m-d',$value);return $d&&$d->format('Y-m-d')===$value; }
function next_recurring_date(string $date,string $frequency,?int $anchorDay=null): string {
    $current=new DateTimeImmutable($date);
    if($frequency==='weekly')return$current->modify('+7 days')->format('Y-m-d');
    $anchor=$anchorDay?:((int)$current->format('j'));$first=$current->modify('first day of next month');$day=min($anchor,(int)$first->format('t'));
    return$first->setDate((int)$first->format('Y'),(int)$first->format('m'),$day)->format('Y-m-d');
}
function materialize_recurring_expenses(PDO $pdo): void {
    $today=date('Y-m-d');$items=$pdo->query("SELECT * FROM recurring_expenses WHERE active=1 AND next_due_date<=".$pdo->quote($today)." ORDER BY next_due_date,id")->fetchAll();
    foreach($items as$item){$due=$item['next_due_date'];$guard=0;$pdo->beginTransaction();try{
        while($due<=$today&&$guard++<520){
            $pdo->prepare('INSERT OR IGNORE INTO expenses(amount_minor,currency,merchant,expense_date,category_id,account,account_id,payment_method,status,tags,notes,tax_deductible,receipt_path,recurring_id,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([(int)$item['amount_minor'],$item['currency'],$item['merchant'],$due,$item['category_id'],$item['account']??'',$item['account_id']??null,$item['payment_method']??'',in_array($item['status']??'cleared',['cleared','pending','reimbursable'],true)?$item['status']:'cleared',$item['tags']??'',$item['notes']??'',(int)($item['tax_deductible']??0),null,$item['id'],now(),now()]);
            $due=next_recurring_date($due,$item['frequency'],isset($item['anchor_day'])?(int)$item['anchor_day']:null);
        }
        $pdo->prepare('UPDATE recurring_expenses SET next_due_date=?,updated_at=? WHERE id=?')->execute([$due,now(),$item['id']]);$pdo->commit();
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}}
}
function materialize_recurring_income(PDO $pdo): void {
    $today=date('Y-m-d');$items=$pdo->query("SELECT * FROM recurring_income WHERE active=1 AND next_due_date<=".$pdo->quote($today)." ORDER BY next_due_date,id")->fetchAll();
    foreach($items as$item){$due=$item['next_due_date'];$guard=0;$pdo->beginTransaction();try{while($due<=$today&&$guard++<520){$pdo->prepare('INSERT OR IGNORE INTO income(amount_minor,currency,source,income_date,account,account_id,notes,recurring_income_id,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([(int)$item['amount_minor'],$item['currency'],$item['source'],$due,'',$item['account_id'],$item['notes']??'',$item['id'],now(),now()]);$due=next_recurring_date($due,$item['frequency'],(int)($item['anchor_day']??0));}$pdo->prepare('UPDATE recurring_income SET next_due_date=?,updated_at=? WHERE id=?')->execute([$due,now(),$item['id']]);$pdo->commit();}catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}}
}
function financial_account_balance(PDO $pdo,int $id): int {
    $s=$pdo->prepare("SELECT a.opening_balance_minor+
      COALESCE((SELECT SUM(i.amount_minor) FROM income i WHERE i.account_id=a.id),0)-COALESCE((SELECT SUM(e.amount_minor) FROM expenses e WHERE e.account_id=a.id),0)+
      COALESCE((SELECT SUM(x.amount_minor) FROM account_adjustments x WHERE x.account_id=a.id),0)+COALESCE((SELECT SUM(t.amount_minor) FROM account_transfers t WHERE t.to_account_id=a.id),0)-COALESCE((SELECT SUM(t.amount_minor) FROM account_transfers t WHERE t.from_account_id=a.id),0)
      FROM financial_accounts a WHERE a.id=?");$s->execute([$id]);return(int)($s->fetchColumn()?:0);
}
function financial_account_options(PDO $pdo,?int $selected=null,bool $optional=true): string {
    $html=$optional?'<option value="">Not specified</option>':'';foreach($pdo->query('SELECT * FROM financial_accounts WHERE active=1 ORDER BY name')as$a)$html.='<option value="'.$a['id'].'" '.($selected===(int)$a['id']?'selected':'').'>'.e($a['name']).' ('.e($a['currency']).')</option>';return$html;
}
function convert_minor(PDO $pdo,int $amount,string $from,string $base): int {
    if($from===$base)return$amount;$s=$pdo->prepare('SELECT rate_to_base FROM fx_rates WHERE currency=?');$s->execute([$from]);$rate=$s->fetchColumn();return$rate===false?0:(int)round($amount*(float)$rate);
}
function loan_total_base(PDO $pdo,string $direction,string $base): int { $s=$pdo->prepare('SELECT currency,SUM(outstanding_minor) total FROM loans WHERE direction=? AND outstanding_minor>0 GROUP BY currency');$s->execute([$direction]);$total=0;foreach($s as$row)$total+=convert_minor($pdo,(int)$row['total'],$row['currency'],$base);return$total; }
function detect_mime(string $path): string {
    if(class_exists('finfo'))return (string)(new finfo(FILEINFO_MIME_TYPE))->file($path);
    $image=@getimagesize($path);if($image&&!empty($image['mime']))return (string)$image['mime'];
    $head=file_get_contents($path,false,null,0,8);return str_starts_with((string)$head,'%PDF-')?'application/pdf':'application/octet-stream';
}

function base32_encode(string $data): string { $a='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';$bits='';foreach(str_split($data)as$c)$bits.=str_pad(decbin(ord($c)),8,'0',STR_PAD_LEFT);$out='';foreach(str_split($bits,5)as$x)$out.=$a[bindec(str_pad($x,5,'0'))];return $out; }
function base32_decode(string $value): string { $a='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';$bits='';$value=strtoupper(preg_replace('/[^A-Z2-7]/i','',$value));foreach(str_split($value)as$c){$p=strpos($a,$c);if($p===false)return '';$bits.=str_pad(decbin($p),5,'0',STR_PAD_LEFT);}$out='';foreach(str_split($bits,8)as$b)if(strlen($b)===8)$out.=chr(bindec($b));return $out; }
function totp_code(string $secret,?int $time=null): string { $counter=intdiv($time??time(),30);$bin=pack('N2',0,$counter);$hash=hash_hmac('sha1',$bin,base32_decode($secret),true);$offset=ord($hash[19])&0xf;$value=unpack('N',substr($hash,$offset,4))[1]&0x7fffffff;return str_pad((string)($value%1000000),6,'0',STR_PAD_LEFT); }
function totp_verify(string $secret,string $code): bool { $code=preg_replace('/\D/','',$code);if(strlen($code)!==6)return false;foreach([-1,0,1]as$window)if(hash_equals(totp_code($secret,time()+$window*30),$code))return true;return false; }
function recovery_codes(): array { $out=[];for($i=0;$i<8;$i++)$out[]=strtoupper(bin2hex(random_bytes(4))).'-'.strtoupper(bin2hex(random_bytes(2)));return $out; }
function recovery_hashes(array $codes): string { return json_encode(array_map(fn($c)=>password_hash(str_replace(' ','',strtoupper($c)),PASSWORD_DEFAULT),$codes)); }
function consume_recovery_code(array $user,string $code): bool { $hashes=json_decode($user['two_factor_recovery']??'[]',true)?:[];$code=str_replace(' ','',strtoupper(trim($code)));foreach($hashes as$i=>$hash)if(password_verify($code,$hash)){unset($hashes[$i]);db()->prepare('UPDATE users SET two_factor_recovery=?,updated_at=? WHERE id=?')->execute([json_encode(array_values($hashes)),now(),$user['id']]);audit('auth.recovery_code_used',[],(int)$user['id']);return true;}return false; }

function refresh_human_challenge(): void {
    $a=random_int(2,12);$b=random_int(2,12);$operator=random_int(0,1)===1?'+':'−';
    if($operator==='−'&&$b>$a)[$a,$b]=[$b,$a];
    $_SESSION['human_challenge']=['a'=>$a,'b'=>$b,'operator'=>$operator,'answer'=>$operator==='+'?$a+$b:$a-$b,'nonce'=>bin2hex(random_bytes(12)),'issued_at'=>time()];
}
function human_challenge(): array {
    $challenge=$_SESSION['human_challenge']??null;
    if(!$challenge||time()-(int)$challenge['issued_at']>900){refresh_human_challenge();$challenge=$_SESSION['human_challenge'];}
    return $challenge;
}
function verify_human_challenge(string $answer,string $honeypot): bool {
    $challenge=$_SESSION['human_challenge']??null;unset($_SESSION['human_challenge']);
    if(!$challenge||$honeypot!==''||time()-(int)$challenge['issued_at']<2||time()-(int)$challenge['issued_at']>900)return false;
    return ctype_digit(trim($answer))&&hash_equals((string)$challenge['answer'],trim($answer));
}
function human_challenge_svg(array $challenge): string {
    $noise='';for($i=0;$i<8;$i++){$x1=random_int(0,240);$y1=random_int(0,70);$x2=random_int(0,240);$y2=random_int(0,70);$noise.='<line x1="'.$x1.'" y1="'.$y1.'" x2="'.$x2.'" y2="'.$y2.'"/>';}
    $text=e($challenge['a'].' '.$challenge['operator'].' '.$challenge['b'].' = ?');
    return '<svg xmlns="http://www.w3.org/2000/svg" width="240" height="70" viewBox="0 0 240 70"><rect width="240" height="70" rx="10" fill="#f4f1ff"/><g stroke="#d8d1f7" stroke-width="1">'.$noise.'</g><text x="120" y="46" text-anchor="middle" font-family="ui-monospace,monospace" font-size="28" font-weight="700" letter-spacing="4" fill="#382b72">'.$text.'</text></svg>';
}

function issue_email_verification(array $user): bool {
    $token=bin2hex(random_bytes(32));$sent=now();$expires=gmdate('Y-m-d H:i:s',time()+86400);
    db()->prepare('UPDATE users SET email_verification_hash=?,email_verification_expires_at=?,email_verification_sent_at=?,updated_at=? WHERE id=?')->execute([hash('sha256',$token),$expires,$sent,$sent,$user['id']]);
    $link=rtrim(config('base_url'),'/').'/verify-email?email='.rawurlencode($user['email']).'&token='.$token;
    $subject='Confirm your HeliosTracker email';
    $message="Hello {$user['name']},\n\nConfirm your email address to activate your HeliosTracker account:\n\n{$link}\n\nThis link expires in 24 hours. If you did not create this account, you can ignore this message.\n\nHeliosTracker";
    $headers=['From: HeliosTracker <helios@quantumnet.space>','Reply-To: mariuserbanica@proton.me','Content-Type: text/plain; charset=UTF-8','X-Mailer: HeliosTracker'];
    return @mail($user['email'],$subject,$message,implode("\r\n",$headers),'-fhelios@quantumnet.space');
}

function issue_password_reset(array $user): bool {
    db()->prepare('DELETE FROM password_reset_tokens WHERE user_id=? OR expires_at<? OR used_at IS NOT NULL')->execute([(int)$user['id'],now()]);
    $token=bin2hex(random_bytes(32));$created=now();$expires=gmdate('Y-m-d H:i:s',time()+3600);
    db()->prepare('INSERT INTO password_reset_tokens(user_id,token_hash,expires_at,created_at) VALUES(?,?,?,?)')->execute([(int)$user['id'],hash('sha256',$token),$expires,$created]);
    $link=rtrim(config('base_url'),'/').'/reset-password?email='.rawurlencode($user['email']).'&token='.$token;
    $subject='Reset your HeliosTracker password';
    $message="Hello {$user['name']},\n\nUse this secure link to reset your HeliosTracker password:\n\n{$link}\n\nThis link expires in one hour and can only be used once. If you did not request a password reset, you can ignore this message.\n\nMake sure to check your spam folder for emails from HeliosTracker.\n\nHeliosTracker";
    $headers=['From: HeliosTracker <helios@quantumnet.space>','Reply-To: mariuserbanica@proton.me','Content-Type: text/plain; charset=UTF-8','X-Mailer: HeliosTracker'];
    return @mail($user['email'],$subject,$message,implode("\r\n",$headers),'-fhelios@quantumnet.space');
}
function password_reset_record(string $email,string $token): ?array {
    if(strlen($token)!==64)return null;
    $s=db()->prepare('SELECT t.*,u.name,u.email,u.status FROM password_reset_tokens t JOIN users u ON u.id=t.user_id WHERE u.email=? AND t.token_hash=? AND t.used_at IS NULL AND t.expires_at>?');
    $s->execute([strtolower(trim($email)),hash('sha256',$token),now()]);
    $row=$s->fetch();
    return $row?:null;
}
function consume_password_reset(int $tokenId,int $userId,string $password): void {
    db()->beginTransaction();
    try {
        db()->prepare('UPDATE users SET password_hash=?,updated_at=? WHERE id=?')->execute([password_hash($password,PASSWORD_DEFAULT),now(),$userId]);
        db()->prepare('UPDATE password_reset_tokens SET used_at=? WHERE id=? AND used_at IS NULL')->execute([now(),$tokenId]);
        db()->prepare('DELETE FROM trusted_2fa_tokens WHERE user_id=?')->execute([$userId]);
        db()->commit();
        clear_trusted_2fa_cookie();
    } catch (Throwable $e) {
        if(db()->inTransaction())db()->rollBack();
        throw $e;
    }
}

function qr_data_uri(string $data): string {
    $result=\Endroid\QrCode\Builder\Builder::create()->writer(new \Endroid\QrCode\Writer\PngWriter())->data($data)->encoding(new \Endroid\QrCode\Encoding\Encoding('UTF-8'))->errorCorrectionLevel(\Endroid\QrCode\ErrorCorrectionLevel::Medium)->size(260)->margin(12)->build();
    return $result->getDataUri();
}

function store_avatar(array $user): ?string {
    if(empty($_FILES['avatar'])||($_FILES['avatar']['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE)return $user['avatar_path']??null;
    $file=$_FILES['avatar'];if($file['error']!==UPLOAD_ERR_OK||$file['size']>2*1024*1024)throw new InvalidArgumentException('Profile picture must be a JPG, PNG or WebP under 2 MB.');
    $mime=detect_mime($file['tmp_name']);$loaders=['image/jpeg'=>'imagecreatefromjpeg','image/png'=>'imagecreatefrompng','image/webp'=>'imagecreatefromwebp'];if(!isset($loaders[$mime])||!function_exists($loaders[$mime]))throw new InvalidArgumentException('Profile picture must be a valid JPG, PNG or WebP image.');
    $info=@getimagesize($file['tmp_name']);if(!$info||$info[0]<64||$info[1]<64||$info[0]>6000||$info[1]>6000)throw new InvalidArgumentException('Profile picture dimensions must be between 64 and 6000 pixels.');
    $source=@$loaders[$mime]($file['tmp_name']);if(!$source)throw new InvalidArgumentException('The profile picture could not be read.');
    $size=min($info[0],$info[1]);$srcX=(int)(($info[0]-$size)/2);$srcY=(int)(($info[1]-$size)/2);$target=imagecreatetruecolor(512,512);$background=imagecolorallocate($target,255,255,255);imagefill($target,0,0,$background);imagecopyresampled($target,$source,0,0,$srcX,$srcY,512,512,$size,$size);
    $dir=config('storage').'/avatars/'.$user['uuid'];if(!is_dir($dir))mkdir($dir,0700,true);$name=bin2hex(random_bytes(16)).'.webp';$path=$dir.'/'.$name;
    if(!imagewebp($target,$path,88)){imagedestroy($source);imagedestroy($target);throw new RuntimeException('Could not save the profile picture.');}imagedestroy($source);imagedestroy($target);chmod($path,0600);
    if(!empty($user['avatar_path'])){$old=$dir.'/'.basename($user['avatar_path']);if(is_file($old))@unlink($old);}return $name;
}
function store_captured_receipt(array $user,?string $existing=null): ?string {
    $data=trim((string)($_POST['captured_receipt_data']??''));if($data==='')return null;
    if(!preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=\\r\\n]+)$#',$data,$m))throw new InvalidArgumentException('The captured receipt image could not be read.');
    $binary=base64_decode(preg_replace('/\\s+/','',$m[2]),true);if($binary===false||strlen($binary)<1000||strlen($binary)>config('receipt_max_bytes'))throw new InvalidArgumentException('Captured receipt must be an image under 5 MB.');
    $tmp=tempnam(sys_get_temp_dir(),'helios_receipt_');if($tmp===false)throw new RuntimeException('Could not prepare the captured receipt.');file_put_contents($tmp,$binary);
    $mime=detect_mime($tmp);$ext=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];if(!isset($ext[$mime])){@unlink($tmp);throw new InvalidArgumentException('Captured receipt must be a JPG, PNG or WebP image.');}
    if(!@getimagesize($tmp)){@unlink($tmp);throw new InvalidArgumentException('Captured receipt image is invalid.');}
    $dir=config('storage').'/receipts/'.$user['uuid'];if(!is_dir($dir))mkdir($dir,0700,true);$name=bin2hex(random_bytes(16)).'.'.$ext[$mime];$path=$dir.'/'.$name;
    if(!rename($tmp,$path)){@unlink($tmp);throw new RuntimeException('Could not store the captured receipt.');}
    chmod($path,0600);if($existing&&is_file($dir.'/'.basename($existing)))@unlink($dir.'/'.basename($existing));return $name;
}
function avatar_markup(array $user,string $class=''): string {
    if(!empty($user['avatar_path']))return '<img class="avatar avatar-photo '.e($class).'" src="/avatars/'.(int)$user['id'].'?v='.rawurlencode((string)$user['updated_at']).'" alt="'.e($user['name']).'">';
    return '<span class="avatar '.e($class).'">'.e(strtoupper(substr($user['name'],0,1))).'</span>';
}
function remove_tree(string $path): void {
    if(!file_exists($path))return;$storage=realpath(config('storage'));$real=realpath($path);if(!$storage||!$real||!str_starts_with($real,$storage.DIRECTORY_SEPARATOR))return;
    if(is_file($real)||is_link($real)){@unlink($real);return;}foreach(new FilesystemIterator($real,FilesystemIterator::SKIP_DOTS)as$item)remove_tree($item->getPathname());@rmdir($real);
}

function abort(int $status,string $message): never { http_response_code($status);render('Error '.$status,'<div class="empty-state"><div class="empty-icon">!</div><h1>'.e($message).'</h1><p>The request could not be completed.</p><a class="btn btn-primary" href="/">Go back</a></div>',['minimal'=>true]);exit; }

function icon(string $name,int $size=20): string {
    $paths=['grid'=>'<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>','receipt'=>'<path d="M6 2h12v20l-3-2-3 2-3-2-3 2V2Z"/><path d="M9 7h6M9 11h6M9 15h3"/>','chart'=>'<path d="M3 3v18h18"/><path d="m7 16 4-5 4 3 5-7"/>','wallet'=>'<path d="M20 7V5a2 2 0 0 0-2-2H5a3 3 0 0 0 0 6h15v10H5a3 3 0 0 1-3-3V6"/><path d="M16 13h.01"/>','landmark'=>'<path d="m3 10 9-6 9 6M5 10v8M9 10v8M15 10v8M19 10v8M3 21h18M2 18h20"/>','settings'=>'<circle cx="12" cy="12" r="3"/><path d="M19 15a7 7 0 1 0-14 0M12 2v3M12 19v3M2 12h3M19 12h3"/>','users'=>'<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>','plus'=>'<path d="M12 5v14M5 12h14"/>','search'=>'<circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/>','logout'=>'<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>','menu'=>'<path d="M4 6h16M4 12h16M4 18h16"/>','x'=>'<path d="M18 6 6 18M6 6l12 12"/>','edit'=>'<path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L8 18l-4 1 1-4Z"/>','trash'=>'<path d="M3 6h18M8 6V4h8v2M19 6l-1 15H6L5 6M10 11v6M14 11v6"/>','download'=>'<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/>','shield'=>'<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/><path d="m9 12 2 2 4-4"/>','user'=>'<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>','calendar'=>'<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18"/>','arrow'=>'<path d="m9 18 6-6-6-6"/>','check'=>'<path d="m5 12 4 4L19 6"/>','alert'=>'<path d="M10.3 2.9 1.8 17a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 2.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4M12 17h.01"/>','tag'=>'<path d="M20.6 13.6 11 4H4v7l9.6 9.6a2 2 0 0 0 2.8 0l4.2-4.2a2 2 0 0 0 0-2.8Z"/><path d="M7.5 7.5h.01"/>'];
    $paths['income']='<path d="M12 2v14M7 11l5 5 5-5"/><path d="M4 20h16"/>';
    $paths['assets']='<path d="M4 19V9M10 19V5M16 19v-7M22 19H2"/>';
    $paths['version']='<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>';
    return '<svg aria-hidden="true" width="'.$size.'" height="'.$size.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">'.($paths[$name]??$paths['tag']).'</svg>';
}
function nav_item(string $href,string $label,string $iconName,string $active): string { $on=$active===$href||($href!=='/dashboard'&&str_starts_with($active,$href));return '<a href="'.$href.'" class="nav-item '.($on?'active':'').'">'.icon($iconName).'<span>'.e($label).'</span></a>'; }
function render(string $title,string $content,array $options=[]): void {
    $user=current_user();$path=request_path();$minimal=$options['minimal']??false;$flashes=take_flashes();
    $footer='<footer class="site-footer"><p><span>&copy; '.date('Y').' HeliosTracker</span><span class="footer-contacts"><a href="mailto:mariuserbanica@proton.me">mariuserbanica@proton.me</a><i>&middot;</i><a href="https://mariusserbanica.co.uk" target="_blank" rel="noopener noreferrer">mariusserbanica.co.uk</a></span></p><div class="app-coffee-footer-line">' . app_coffee_support_html('Helios') . '</div></footer>';
    header('Content-Type: text/html; charset=UTF-8');header("Content-Security-Policy: default-src 'self'; connect-src 'self' https://appstore.quantumnet.space; img-src 'self' data:; style-src 'self'; script-src 'self'; font-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");header('X-Content-Type-Options: nosniff');header('X-Frame-Options: DENY');header('Referrer-Policy: strict-origin-when-cross-origin');
    $bodyAttrs=$user&&(int)($user['mobile_biometric_enabled']??0)===1?' data-mobile-session-lock data-mobile-lock-csrf="'.e(csrf_token()).'"':'';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#0f172a"><title>'.e($title).' · HeliosTracker</title><link rel="icon" href="/favicon.ico?v=2" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon.png?v=2"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png?v=2"><link rel="stylesheet" href="/assets/app.css?v=17"><link rel="stylesheet" href="/assets/support.css?v=20261127-theme6"></head><body'.$bodyAttrs.'>';
    if($minimal||!$user){echo '<div class="auth-page"><main class="auth-shell">'.$content.'</main>'.$footer.'</div>';}else{echo '<div class="app-shell"><aside class="sidebar" id="sidebar"><div class="brand"><span class="brand-mark"><img src="/assets/heliostracker-logo-ui.png" alt=""></span><span class="brand-name">Helios<span>Tracker</span></span></div><nav>'.nav_item('/dashboard','Overview','grid',$path).nav_item('/expenses','Expenses','receipt',$path).nav_item('/income','Income','income',$path).nav_item('/accounts','Accounts','wallet',$path).nav_item('/wealth','Savings & investments','assets',$path).nav_item('/budgets','Budgets','wallet',$path).nav_item('/loans','Loans','landmark',$path).nav_item('/reports','Reports','chart',$path).nav_item('/alerts','Alerts','alert',$path).nav_item('/automation','Finance tools','settings',$path).'<div class="nav-label">Account</div>'.nav_item('/version','Version','version',$path).nav_item('/settings','Settings','settings',$path).($user['role']==='admin'?nav_item('/admin','Administration','users',$path):'').'</nav><a class="sidebar-version" href="/version" aria-label="View HeliosTracker version history"><span>HeliosTracker</span><strong>v'.e(app_version()).'</strong></a><div class="sidebar-user">'.avatar_markup($user).'<div><strong>'.e($user['name']).'</strong><span>'.e($user['email']).'</span></div><form method="post" action="/logout">'.csrf_field().'<button class="icon-btn" title="Sign out">'.icon('logout',18).'</button></form></div></aside><div class="main-wrap"><header class="topbar"><button class="icon-btn mobile-menu" data-menu aria-label="Open navigation">'.icon('menu').'</button><div class="topbar-spacer"></div><a class="btn btn-secondary btn-sm" href="/income/new">'.icon('income',17).' Add income</a><a class="btn btn-primary btn-sm" href="/expenses/new" aria-label="Add expense">'.icon('plus',17).' Add expense</a></header><main class="content">';foreach($flashes as[$type,$message])echo '<div class="flash flash-'.e($type).'">'.icon($type==='success'?'check':'alert',18).'<span>'.e($message).'</span><button data-dismiss>'.icon('x',16).'</button></div>';echo $content.'</main>'.$footer.'</div><div class="backdrop" data-menu></div></div>';}
    echo '<script src="/assets/app.js?v=15" defer></script></body></html>';
}
function page_header(string $eyebrow,string $title,string $description='',string $actions=''): string { return '<div class="page-head"><div><span class="eyebrow">'.e($eyebrow).'</span><h1>'.e($title).'</h1>'.($description?'<p>'.e($description).'</p>':'').'</div>'.($actions?'<div class="page-actions">'.$actions.'</div>':'').'</div>'; }
function category_options(PDO $tdb,?int $selected=null,bool $all=false): string { $html=$all?'<option value="">All categories</option>':'<option value="">Uncategorised</option>';foreach($tdb->query('SELECT * FROM categories ORDER BY name')as$c)$html.='<option value="'.$c['id'].'" '.($selected===(int)$c['id']?'selected':'').'>'.e($c['name']).'</option>';return $html; }
function store_receipt(array $user,?string $existing=null): ?string {
    $captured=store_captured_receipt($user,$existing);if($captured)return $captured;
    if(empty($_FILES['receipt'])||($_FILES['receipt']['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE)return $existing;$file=$_FILES['receipt'];
    if($file['error']!==UPLOAD_ERR_OK||$file['size']>config('receipt_max_bytes'))throw new InvalidArgumentException('Receipt must be a JPG, PNG, WebP or PDF under 5 MB.');
    $mime=detect_mime($file['tmp_name']);$ext=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','application/pdf'=>'pdf'];if(!isset($ext[$mime]))throw new InvalidArgumentException('Unsupported receipt file type.');
    $dir=config('storage').'/receipts/'.$user['uuid'];if(!is_dir($dir))mkdir($dir,0700,true);$name=bin2hex(random_bytes(16)).'.'.$ext[$mime];if(!move_uploaded_file($file['tmp_name'],$dir.'/'.$name))throw new RuntimeException('Could not store the receipt.');if($existing&&is_file($dir.'/'.basename($existing)))@unlink($dir.'/'.basename($existing));return $name;
}

db();
