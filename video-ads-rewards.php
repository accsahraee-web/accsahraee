<?php
/**
 * Plugin Name: Video Ads Rewards System - Fixed 24h Limit with Referral
 * Plugin URI: https://example.com/video-ads-rewards
 * Description: سیستم کامل تبلیغات ویدیویی با کیف پول کاربری و سیستم زیرمجموعه‌گیری - نسخه نهایی با محدودیت 24 ساعته
 * Version: 4.2.0
 * Author: Your Name
 * License: GPL v2 or later
 * Text Domain: video-ads-rewards
 */

if (!defined('ABSPATH')) {
    exit;
}

// تعریف ثابت‌های پلاگین
define('VAR_VERSION', '4.2.0');
define('VAR_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('VAR_PLUGIN_URL', plugin_dir_url(__FILE__));
define('VAR_MAX_FILE_SIZE', 100 * 1024 * 1024); // 100MB
define('VAR_DB_VERSION', '4.2.0');
define('VAR_24H_LIMIT', 24 * 60 * 60); // 24 ساعت به ثانیه
define('VAR_REFERRAL_RATE', 10); // درصد پورسانت زیرمجموعه (10%)

class Video_Ads_Rewards_System_Fixed {
    
    private static $instance = null;
    private $upload_dir;
    private $upload_url;
    private $table_prefix;
    private $current_video_id = null;
    
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    public function ajax_handle_registration() {
    // دریافت داده‌ها
    $username = sanitize_user($_POST['username']);
    $email = sanitize_email($_POST['email']);
    $password = $_POST['password'];
    $ref_code = isset($_POST['ref']) ? intval($_POST['ref']) : 0;
    
    // اعتبارسنجی
    if (empty($username) || empty($email) || empty($password)) {
        wp_send_json_error(array('message' => 'لطفا تمام فیلدها را پر کنید.'));
    }
    
    if (username_exists($username)) {
        wp_send_json_error(array('message' => 'این نام کاربری قبلاً ثبت شده.'));
    }
    
    if (email_exists($email)) {
        wp_send_json_error(array('message' => 'این ایمیل قبلاً ثبت شده.'));
    }
    
    // ایجاد کاربر
    $user_id = wp_create_user($username, $password, $email);
    
    if (is_wp_error($user_id)) {
        wp_send_json_error(array('message' => $user_id->get_error_message()));
    }
    
    // ۱. ثبت referral (مهم!)
    if ($ref_code > 0 && $ref_code != $user_id) {
        global $wpdb;
        
        // ثبت مستقیم و بدون شرط
        $wpdb->insert($wpdb->prefix . 'var_referrals', array(
            'referrer_id'    => $ref_code,
            'referred_id'    => $user_id,
            'referral_code'  => (string) $ref_code,
            'status'         => 'active',
            'created_at'     => current_time('mysql')
        ));
        
        error_log("🎉 ثبت referral موفق: معرف=$ref_code, جدید=$user_id");
        
        // ایجاد کیف پول برای کاربر جدید
        $this->create_wallet_if_not_exists($user_id);
        
        // ایمیل به معرف (اختیاری)
        $this->send_referral_notification($ref_code, $user_id);
    }
    
    // ۲. لاگین خودکار کاربر (اختیاری)
    // wp_set_current_user($user_id);
    // wp_set_auth_cookie($user_id);
    
    wp_send_json_success(array(
        'message' => 'ثبت نام با موفقیت انجام شد. هم‌اکنون می‌توانید وارد شوید.',
        'user_id' => $user_id
    ));
}
// ==================== سیستم خرید پلن ====================

/**
 * تعریف پلن‌های مختلف
 */
private $plans = array(
    'basic' => array(
        'name' => 'پلن پایه',
        'price' => 1000000, // تومان
        'features' => array(
            'دسترسی به ویدیوهای معمولی',
            'تعداد زیرمجموعه های اجاره ای 2 نفر',
            '۱۰٪ پورسانت زیرمجموعه'
        ),
        'duration' => 30, // روز
        'daily_video_limit' => 10,
        'video_reward_multiplier' => 1.0
    ),
    'pro' => array(
        'name' => 'پلن حرفه‌ای',
        'price' => 5000000,
        'features' => array(
            'دسترسی به ویدیوهای ویژه',
            'تعداد زیرمجموعه های اجاره ای 10 نفر',
            '۱۵٪ پورسانت زیرمجموعه',
            'بدون محدودیت روزانه',
            'پشتیبانی اولویت‌دار'
        ),
        'duration' => 30,
        'daily_video_limit' => 50,
        'video_reward_multiplier' => 2.0
    ),
    'vip' => array(
        'name' => 'پلن VIP',
        'price' => 10000000,
        'features' => array(
            'دسترسی به تمام ویدیوها',
            'تعداد زیرمجموعه های اجاره ای 20 نفر',
            '۲۰٪ پورسانت زیرمجموعه',
            'بدون محدودیت روزانه',
            'پشتیبانی VIP',
            'هدیه ماهانه'
        ),
        'duration' => 30,
        'daily_video_limit' => 999, // عدد بزرگ برای نمایش بدون محدودیت
        'video_reward_multiplier' => 3.0
    )
);

/**
 * دریافت پلن فعلی کاربر
 */
/**
 * دریافت پلن فعلی کاربر - نسخه به‌روزرسانی شده
 */
public function get_user_plan($user_id) {
    global $wpdb;
    
    error_log("🔍 بررسی پلن کاربر: $user_id");
    
    $plan = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_user_plans 
        WHERE user_id = %d 
        AND status = 'active'
        ORDER BY expire_date DESC 
        LIMIT 1",
        $user_id
    ));
    
    if ($plan) {
        error_log("✅ پلن کاربر یافت شد: ID={$plan->id}, Plan={$plan->plan_id}, Expire={$plan->expire_date}");
    } else {
        error_log("ℹ️ کاربر پلن فعال ندارد");
    }
    
    if (!$plan || strtotime($plan->expire_date) < current_time('timestamp')) {
        return array(
            'plan_id' => 'free',
            'plan_name' => 'رایگان',
            'expire_date' => null,
            'daily_video_limit' => 3,
            'video_reward_multiplier' => 1.0,
            'referral_rate' => VAR_REFERRAL_RATE
        );
    }
    
    return array(
        'plan_id' => $plan->plan_id,
        'plan_name' => $this->plans[$plan->plan_id]['name'] ?? 'ناشناخته',
        'expire_date' => $plan->expire_date,
        'daily_video_limit' => $this->plans[$plan->plan_id]['daily_video_limit'] ?? 10,
        'video_reward_multiplier' => $this->plans[$plan->plan_id]['video_reward_multiplier'] ?? 1.0,
        'referral_rate' => $this->get_plan_referral_rate($plan->plan_id)
    );
}

/**
 * دریافت نرخ پورسانت بر اساس پلن
 */
private function get_plan_referral_rate($plan_id) {
    $rates = array(
        'free' => VAR_REFERRAL_RATE,
        'basic' => 10,
        'pro' => 15,
        'vip' => 20
    );
    
    return $rates[$plan_id] ?? VAR_REFERRAL_RATE;
}

/**
 * خرید پلن توسط کاربر
 */
/**
 * خرید پلن توسط کاربر - نسخه اصلاح شده
 */
public function purchase_plan($user_id, $plan_id, $payment_method = 'wallet') {
    global $wpdb;
    
    error_log("🔄 شروع فرآیند خرید پلن");
    error_log("👤 کاربر: $user_id");
    error_log("📋 پلن: $plan_id");
    error_log("💰 روش پرداخت: $payment_method");
	
	    $purchase_check = $this->can_purchase_new_plan($user_id);
    
    if (!$purchase_check['can_purchase']) {
        error_log("❌ کاربر نمی‌تواند پلن جدید بخرد: " . $purchase_check['reason']);
        return array(
            'success' => false, 
            'message' => $purchase_check['reason'],
            'code' => 'active_plan_exists'
        );
    }
    
    if (!isset($this->plans[$plan_id])) {
        error_log("❌ پلن نامعتبر: $plan_id");
        return array('success' => false, 'message' => 'پلن انتخاب شده معتبر نیست.');
    }
    
    $plan = $this->plans[$plan_id];
    $user_plan = $this->get_user_plan($user_id);
    
    error_log("📊 اطلاعات پلن: " . print_r($plan, true));
    error_log("📊 پلن فعلی کاربر: " . print_r($user_plan, true));
    
    // بررسی موجودی اگر پرداخت از کیف پول باشد
    if ($payment_method === 'wallet') {
        $wallet = $wpdb->get_row($wpdb->prepare(
            "SELECT balance FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
            $user_id
        ));
        
        error_log("💰 موجودی کیف پول: " . ($wallet ? $wallet->balance : 'ندارد'));
        
        if (!$wallet) {
            error_log("❌ کیف پول کاربر وجود ندارد");
            return array(
                'success' => false, 
                'message' => 'کیف پول شما یافت نشد.'
            );
        }
        
        if (floatval($wallet->balance) < $plan['price']) {
            error_log("❌ موجودی ناکافی: {$wallet->balance} < {$plan['price']}");
            return array(
                'success' => false, 
                'message' => 'موجودی کیف پول شما کافی نیست.'
            );
        }
    }
    
    // پرداخت از کیف پول
    if ($payment_method === 'wallet') {
        // کسر از کیف پول
        $new_balance = floatval($wallet->balance) - $plan['price'];
        $result = $wpdb->update(
            "{$wpdb->prefix}var_wallets",
            array('balance' => $new_balance),
            array('user_id' => $user_id)
        );
        
        if ($result === false) {
            error_log("❌ خطا در کسر از کیف پول");
            return array(
                'success' => false, 
                'message' => 'خطا در پرداخت از کیف پول.'
            );
        }
        
        error_log("✅ از کیف پول کسر شد. موجودی جدید: $new_balance");
        
        // ثبت تراکنش
        $transaction_result = $wpdb->insert("{$wpdb->prefix}var_transactions", array(
            'user_id' => $user_id,
            'amount' => $plan['price'],
            'type' => 'debit',
            'description' => sprintf('خرید پلن %s', $plan['name']),
            'status' => 'completed',
            'created_at' => current_time('mysql')
        ));
        
        if ($transaction_result === false) {
            error_log("❌ خطا در ثبت تراکنش: " . $wpdb->last_error);
        } else {
            error_log("✅ تراکنش ثبت شد. ID: " . $wpdb->insert_id);
        }
    }
    
    // محاسبه تاریخ انقضا
    $current_date = current_time('mysql');
    $expire_date = date('Y-m-d H:i:s', strtotime("+{$plan['duration']} days"));
    
    error_log("📅 تاریخ خرید: $current_date");
    error_log("📅 تاریخ انقضا پایه: $expire_date");
    
    // اگر کاربر پلن فعال دارد، تاریخ انقضا را تمدید کن
    if ($user_plan['plan_id'] !== 'free' && strtotime($user_plan['expire_date']) > current_time('timestamp')) {
        $current_expire = strtotime($user_plan['expire_date']);
        $expire_date = date('Y-m-d H:i:s', strtotime("+{$plan['duration']} days", $current_expire));
        error_log("📅 تمدید پلن. انقضای جدید: $expire_date");
    }
    
    // ذخیره/به‌روزرسانی پلن کاربر
    $existing = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}var_user_plans WHERE user_id = %d AND plan_id = %s",
        $user_id, $plan_id
    ));
    
    error_log("🔍 بررسی پلن موجود: " . ($existing ? "دارد (ID: $existing)" : "ندارد"));
    
    if ($existing) {
        $result = $wpdb->update(
            "{$wpdb->prefix}var_user_plans",
            array(
                'expire_date' => $expire_date,
                'status' => 'active',
                'price' => $plan['price'],
                'payment_method' => $payment_method,
                'updated_at' => $current_date
            ),
            array('id' => $existing)
        );
        
        if ($result === false) {
            error_log("❌ خطا در به‌روزرسانی پلن: " . $wpdb->last_error);
            return array(
                'success' => false, 
                'message' => 'خطا در به‌روزرسانی پلن.'
            );
        }
        
        error_log("✅ پلن به‌روزرسانی شد. ردیف‌های تأثیرگرفته: $result");
    } else {
        $data = array(
            'user_id' => $user_id,
            'plan_id' => $plan_id,
            'purchase_date' => $current_date,
            'expire_date' => $expire_date,
            'price' => $plan['price'],
            'payment_method' => $payment_method,
            'status' => 'active',
            'created_at' => $current_date,
            'updated_at' => $current_date
        );
        
        error_log("📝 داده‌های پلن برای ثبت: " . print_r($data, true));
        
        $result = $wpdb->insert("{$wpdb->prefix}var_user_plans", $data);
        
        if ($result === false) {
            error_log("❌ خطا در ثبت پلن: " . $wpdb->last_error);
            return array(
                'success' => false, 
                'message' => 'خطا در ثبت پلن.'
            );
        }
        
        $new_id = $wpdb->insert_id;
        error_log("✅ پلن جدید ثبت شد. ID: $new_id");
    }
    
    // ارسال ایمیل تایید
    $this->send_plan_purchase_email($user_id, $plan_id);
    
    error_log("🎉 خرید پلن با موفقیت تکمیل شد");
    
    return array(
        'success' => true,
        'message' => sprintf('پلن %s با موفقیت خریداری شد. تاریخ انقضا: %s', 
            $plan['name'], 
            date_i18n('Y/m/d H:i', strtotime($expire_date))
        ),
        'expire_date' => $expire_date
    );
}

/**
 * ارسال ایمیل خرید پلن
 */
private function send_plan_purchase_email($user_id, $plan_id) {
    $user = get_user_by('id', $user_id);
    $plan = $this->plans[$plan_id];
    
    $subject = sprintf('تایید خرید پلن %s - %s', $plan['name'], get_bloginfo('name'));
    $message = sprintf(__("
سلام %s،

خرید پلن %s شما با موفقیت انجام شد.

مشخصات پلن:
• نام پلن: %s
• قیمت: %s تومان
• مدت زمان: %s روز
• محدودیت ویدیوی روزانه: %s
• ضریب پاداش: %s برابر

امکانات:
%s

با تشکر از اعتماد شما
%s
", 'video-ads-rewards'),
        $user->display_name,
        $plan['name'],
        $plan['name'],
        number_format($plan['price']),
        $plan['duration'],
        $plan['daily_video_limit'] == 999 ? 'بدون محدودیت' : $plan['daily_video_limit'],
        $plan['video_reward_multiplier'],
        implode("\n• ", $plan['features']),
        get_bloginfo('name')
    );
    
    wp_mail($user->user_email, $subject, $message);
}
    private function __construct() {
        global $wpdb;
        $this->table_prefix = $wpdb->prefix;
        
        // ایجاد مسیرهای آپلود در داخل پلاگین
        $this->upload_dir = VAR_PLUGIN_DIR . 'uploads/videos/';
        $this->upload_url = VAR_PLUGIN_URL . 'uploads/videos/';
        
        $this->init();
		add_action('init', function() {
    if (!session_id() && !headers_sent()) {
        session_start();
    }
});

    }
    
    private function init() {
        // ایجاد پوشه‌ها
        $this->create_directories();
        
        // بارگذاری ترجمه
        load_plugin_textdomain('video-ads-rewards', false, dirname(plugin_basename(__FILE__)) . '/languages');
        
        // ثبت هوک‌ها
        register_activation_hook(__FILE__, array($this, 'activate'));
        register_deactivation_hook(__FILE__, array($this, 'deactivate'));
        
        // بارگذاری استایل‌ها و اسکریپت‌ها
        add_action('wp_enqueue_scripts', array($this, 'enqueue_scripts'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        
        // ثبت شورت‌کدها
        add_action('init', array($this, 'register_shortcodes'));
        
        // افزودن منوی ادمین
        add_action('admin_menu', array($this, 'add_admin_menu'));
        
        // ثبت Ajax actions
        $this->register_ajax_actions();
        
        // ایجاد جداول دیتابیس
        add_action('admin_init', array($this, 'create_tables'));
        
        // بارگذاری فایل‌های ترجمه
        add_action('plugins_loaded', array($this, 'load_textdomain'));
        
        // اضافه کردن ویدیو جی‌اس
        add_action('wp_footer', array($this, 'add_videojs_footer'));
        
        // شروع session برای ذخیره‌سازی موقت
        add_action('init', array($this, 'start_session'));
        
        // ثبت referral cookie هنگام ورود کاربر
        add_action('wp_login', array($this, 'set_referral_cookie_on_login'), 10, 2);
        
        // ثبت referral هنگام ثبت نام کاربر
        add_action('user_register', array($this, 'handle_user_registration'), 10, 1);
    }
    
    public function activate() {
        $this->create_tables();
        update_option('var_db_version', VAR_DB_VERSION);
    }
    
    public function deactivate() {
        // پاک کردن cron jobs یا سایر عملیات غیرفعال‌سازی
    }
    
    public function create_tables() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        
        // جداول اصلی (همانند قبل)
        $sql1 = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}var_videos (
            id INT(11) NOT NULL AUTO_INCREMENT,
            title VARCHAR(255) NOT NULL,
            description TEXT,
            reward DECIMAL(10,2) DEFAULT 0,
            daily_limit INT(11) DEFAULT 1,
            duration INT(11) DEFAULT 60,
            video_file VARCHAR(255),
            thumbnail VARCHAR(255),
            status ENUM('active', 'inactive') DEFAULT 'active',
            views_count INT(11) DEFAULT 0,
            total_rewards DECIMAL(10,2) DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) $charset_collate;";
        
        $sql2 = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}var_wallets (
            id INT(11) NOT NULL AUTO_INCREMENT,
            user_id INT(11) NOT NULL,
            balance DECIMAL(10,2) DEFAULT 0,
            total_earned DECIMAL(10,2) DEFAULT 0,
            total_withdrawn DECIMAL(10,2) DEFAULT 0,
            total_deposited DECIMAL(10,2) DEFAULT 0,
            referral_earnings DECIMAL(10,2) DEFAULT 0,
            last_updated DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY user_id (user_id)
        ) $charset_collate;";
        
        $sql3 = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}var_transactions (
            id INT(11) NOT NULL AUTO_INCREMENT,
            user_id INT(11) NOT NULL,
            amount DECIMAL(10,2) NOT NULL,
            type ENUM('credit', 'debit', 'deposit', 'referral') NOT NULL,
            description TEXT,
            status ENUM('completed', 'pending', 'failed') DEFAULT 'pending',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY user_id (user_id),
            KEY type (type),
            KEY status (status)
        ) $charset_collate;";
        
        $sql4 = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}var_video_views (
            id INT(11) NOT NULL AUTO_INCREMENT,
            user_id INT(11) NOT NULL,
            video_id INT(11) NOT NULL,
            view_date DATE NOT NULL,
            watch_time INT(11) DEFAULT 0,
            is_completed TINYINT(1) DEFAULT 0,
            reward_earned DECIMAL(10,2) DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_view (user_id, video_id, view_date),
            KEY user_id (user_id),
            KEY video_id (video_id),
            KEY view_date (view_date)
        ) $charset_collate;";
        
        // جدول جدید برای سیستم زیرمجموعه‌گیری
        $sql5 = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}var_referrals (
        id INT(11) NOT NULL AUTO_INCREMENT,
        referrer_id INT(11) NOT NULL,
        referred_id INT(11) NOT NULL,
        referral_code VARCHAR(50),
        earnings DECIMAL(10,2) DEFAULT 0,
        status VARCHAR(20) DEFAULT 'active',
        created_at DATETIME,
        PRIMARY KEY (id)
    ) $charset_collate;";
        
        $sql6 = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}var_referral_earnings (
            id INT(11) NOT NULL AUTO_INCREMENT,
            referrer_id INT(11) NOT NULL,
            referred_id INT(11) NOT NULL,
            amount DECIMAL(10,2) NOT NULL,
            source_type ENUM('video_view', 'deposit', 'manual') NOT NULL,
            source_id INT(11),
            description TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY referrer_id (referrer_id),
            KEY referred_id (referred_id),
            KEY source_type (source_type)
        ) $charset_collate;";
		$sql7 = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}var_user_plans (
    id INT(11) NOT NULL AUTO_INCREMENT,
    user_id INT(11) NOT NULL,
    plan_id VARCHAR(50) NOT NULL,
    purchase_date DATETIME NOT NULL,
    expire_date DATETIME NOT NULL,
    price DECIMAL(10,2) NOT NULL,
    payment_method VARCHAR(50) DEFAULT 'wallet',
    status ENUM('active', 'expired', 'cancelled') DEFAULT 'active',
    cancelled_at DATETIME DEFAULT NULL,
    refund_amount DECIMAL(10,2) DEFAULT 0,
    cancellation_reason TEXT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY user_id (user_id),
    KEY plan_id (plan_id),
    KEY expire_date (expire_date),
    KEY status (status)
) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql1);
        dbDelta($sql2);
        dbDelta($sql3);
        dbDelta($sql4);
        dbDelta($sql5);
        dbDelta($sql6);
		dbDelta($sql7);
    }
    
    // ==================== توابع جدید سیستم زیرمجموعه‌گیری ====================
    
    /**
     * تنظیم کوکی referral هنگام ورود کاربر
     */
 public function set_referral_cookie_on_login($user_login, $user) {
    if (isset($_GET['ref'])) {
        $referral_code = sanitize_text_field($_GET['ref']);
        
        // استفاده از session به جای کوکی
        $_SESSION['var_referral_code'] = $referral_code;
        
        // همچنین کوکی هم ذخیره کن (برای احتیاط)
        setcookie('var_referral_code', $referral_code, time() + (30 * 24 * 60 * 60), '/');
    }
}
    
    /**
     * مدیریت ثبت نام کاربر و ثبت referral
     */
/**
 * مدیریت ثبت نام کاربر و ثبت referral
 */
public function handle_user_registration($user_id) {
    $referral_code = null;
    
    // اول session را بررسی کن
    if (isset($_SESSION['var_referral_code'])) {
        $referral_code = $_SESSION['var_referral_code'];
        unset($_SESSION['var_referral_code']);
    }
    // سپس کوکی
    elseif (isset($_COOKIE['var_referral_code'])) {
        $referral_code = $_COOKIE['var_referral_code'];
        setcookie('var_referral_code', '', time() - 3600, '/');
    }
    // سپس GET پارامتر
    elseif (isset($_GET['ref'])) {
        $referral_code = $_GET['ref'];
    }
    
    if ($referral_code) {
        $this->register_referral($user_id, $referral_code);
    }
}
    
    /**
     * ثبت referral جدید
     */
/**
 * ثبت referral جدید
 */
    private function register_referral($referred_id, $referral_code) {
    global $wpdb;
    
    error_log("🔄 شروع ثبت referral: referred_id=$referred_id, code=$referral_code");
    
    // ۱. لاگ همه چیز
    error_log("📝 کوکی: " . ($_COOKIE['var_referral_code'] ?? 'ندارد'));
    error_log("📝 GET ref: " . ($_GET['ref'] ?? 'ندارد'));
    error_log("📝 POST: " . print_r($_POST, true));
    
    // ۲. پیدا کردن کاربر معرف
    $referrer = $this->get_user_by_referral_code($referral_code);
    
    if (!$referrer) {
        error_log("❌ خطا: کاربر معرف پیدا نشد");
        
        // تلاش مجدد - شاید referral_code معتبر نیست
        $referrer_id = intval($referral_code);
        $referrer = get_user_by('id', $referrer_id);
        
        if (!$referrer) {
            error_log("❌ خطا: کاربر با ID $referrer_id هم پیدا نشد");
            return false;
        }
    }
    
    error_log("✅ کاربر معرف: ID={$referrer->ID}, نام={$referrer->user_login}");
    
    // ۳. بررسی دوباره در دیتابیس
    $table_name = $wpdb->prefix . 'var_referrals';
    error_log("📊 جدول: $table_name");
    
    // ۴. بررسی unique constraint
    $existing = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}var_referrals WHERE referred_id = %d",
        $referred_id
    ));
    
    if ($existing) {
        error_log("⚠️ کاربر $referred_id قبلاً ثبت شده (ID: $existing)");
        return false;
    }
    
    // ۵. ثبت جدید
    $data = array(
        'referrer_id' => $referrer->ID,
        'referred_id' => $referred_id,
        'referral_code' => (string) $referrer->ID, // حتماً string باشه
        'status' => 'active',
        'created_at' => current_time('mysql')
    );
    
    error_log("📝 داده‌ها برای ثبت: " . print_r($data, true));
    
    $result = $wpdb->insert($table_name, $data);
    
    if ($result === false) {
        $error = $wpdb->last_error;
        error_log("❌ خطای دیتابیس: $error");
        return false;
    }
    
    $new_id = $wpdb->insert_id;
    error_log("✅ ثبت موفق! ID جدید: $new_id");
    
    // ۶. تأیید
    $check = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_referrals WHERE id = %d",
        $new_id
    ));
    
    if ($check) {
        error_log("🎉 تأیید شد: " . print_r($check, true));
        return true;
    } else {
        error_log("❌ تأیید ناموفق - رکورد پیدا نشد!");
        return false;
    }
}
    
    /**
     * دریافت کاربر بر اساس کد referral
     */
private function get_user_by_referral_code($referral_code) {
    if (empty($referral_code)) {
        return false;
    }
    
    error_log("🔍 جستجوی کاربر با کد: $referral_code");
    
    // ۱. اگر عدد است، جستجو با ID
    if (is_numeric($referral_code)) {
        $user_id = intval($referral_code);
        $user = get_user_by('id', $user_id);
        
        if ($user) {
            error_log("✅ کاربر با ID $user_id پیدا شد: " . $user->user_login);
            return $user;
        }
    }
    
    // ۲. جستجو با نام کاربری
    $user = get_user_by('login', $referral_code);
    if ($user) {
        error_log("✅ کاربر با نام کاربری $referral_code پیدا شد");
        return $user;
    }
    
    // ۳. جستجو با ایمیل
    $user = get_user_by('email', $referral_code);
    if ($user) {
        error_log("✅ کاربر با ایمیل $referral_code پیدا شد");
        return $user;
    }
    
    error_log("❌ کاربر با کد $referral_code پیدا نشد");
    return false;
}
    
    /**
     * ایجاد کیف پول اگر وجود نداشته باشد
     */
private function create_wallet_if_not_exists($user_id) {
    global $wpdb;
    
    $existing = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
        $user_id
    ));
    
    if ($existing == 0) {
        $wpdb->insert("{$wpdb->prefix}var_wallets", array(
            'user_id' => $user_id,
            'balance' => 0,
            'total_earned' => 0,
            'total_withdrawn' => 0,
            'total_deposited' => 0,
            'referral_earnings' => 0, // اضافه کردن این خط
            'last_updated' => current_time('mysql')
        ));
    }
    
    return true;
}
    
    /**
     * ارسال نوتیفیکیشن به معرف
     */
    private function send_referral_notification($referrer_id, $referred_id) {
        $referrer = get_user_by('id', $referrer_id);
        $referred = get_user_by('id', $referred_id);
        
        if ($referrer && $referred) {
            // ارسال ایمیل (اختیاری)
            $subject = sprintf(__('شما یک زیرمجموعه جدید دارید! - %s', 'video-ads-rewards'), get_bloginfo('name'));
            $message = sprintf(__(
                'کاربر %s با ایمیل %s با استفاده از لینک معرفی شما ثبت نام کرد.',
                'video-ads-rewards'
            ), $referred->display_name, $referred->user_email);
            
            wp_mail($referrer->user_email, $subject, $message);
        }
    }
    
    /**
     * ثبت درآمد referral
     */
/**
 * ثبت درآمد referral - نسخه اصلاح شده
 */
public function add_referral_earning($referrer_id, $referred_id, $amount, $source_type = 'video_view', $source_id = null, $description = '') {
    global $wpdb;
    
    error_log("💰 شروع محاسبه پورسانت");
    error_log("📊 معرف: $referrer_id, زیرمجموعه: $referred_id");
    error_log("💵 مبلغ اصلی: $amount, نوع: $source_type");
    
    // ۱. محاسبه پورسانت
    $commission = ($amount * VAR_REFERRAL_RATE) / 100;
    error_log("🎯 درصد پورسانت: " . VAR_REFERRAL_RATE . "% = $commission تومان");
    
    if ($commission <= 0) {
        error_log("❌ پورسانت صفر یا منفی است");
        return false;
    }
    
    // ۲. ثبت در جدول referral_earnings
    $earning_data = array(
        'referrer_id' => $referrer_id,
        'referred_id' => $referred_id,
        'amount' => $commission,
        'source_type' => $source_type,
        'source_id' => $source_id,
        'description' => $description,
        'created_at' => current_time('mysql')
    );
    
    error_log("📝 ثبت در referral_earnings: " . print_r($earning_data, true));
    
    $result1 = $wpdb->insert("{$wpdb->prefix}var_referral_earnings", $earning_data);
    $earning_id = $wpdb->insert_id;
    
    if ($result1 === false) {
        error_log("❌ خطا در ثبت referral_earnings: " . $wpdb->last_error);
        return false;
    }
    error_log("✅ ثبت referral_earnings موفق (ID: $earning_id)");
    
    // ۳. بررسی و به‌روزرسانی کیف پول معرف
    $wallet = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
        $referrer_id
    ));
    
    error_log("👛 بررسی کیف پول معرف $referrer_id: " . ($wallet ? "وجود دارد" : "وجود ندارد"));
    
    if (!$wallet) {
        error_log("📦 ایجاد کیف پول جدید برای معرف $referrer_id");
        $result2 = $wpdb->insert("{$wpdb->prefix}var_wallets", array(
            'user_id' => $referrer_id,
            'balance' => $commission,
            'referral_earnings' => $commission,
            'total_earned' => $commission,
            'last_updated' => current_time('mysql')
        ));
        
        if ($result2 === false) {
            error_log("❌ خطا در ایجاد کیف پول: " . $wpdb->last_error);
        } else {
            error_log("✅ کیف پول جدید ایجاد شد");
            error_log("💰 موجودی جدید: $commission تومان");
        }
    } else {
        // کیف پول قدیمی وجود دارد
        $current_balance = floatval($wallet->balance);
        $current_referral = isset($wallet->referral_earnings) ? floatval($wallet->referral_earnings) : 0;
        
        $new_balance = $current_balance + $commission;
        $new_referral = $current_referral + $commission;
        $new_total_earned = floatval($wallet->total_earned) + $commission;
        
        error_log("📊 موجودی فعلی: $current_balance");
        error_log("📊 پورسانت فعلی: $current_referral");
        error_log("💵 پورسانت جدید: $commission");
        error_log("💰 موجودی جدید: $new_balance");
        
        $result3 = $wpdb->update(
            "{$wpdb->prefix}var_wallets",
            array(
                'balance' => $new_balance,
                'referral_earnings' => $new_referral,
                'total_earned' => $new_total_earned,
                'last_updated' => current_time('mysql')
            ),
            array('user_id' => $referrer_id)
        );
        
        if ($result3 === false) {
            error_log("❌ خطا در به‌روزرسانی کیف پول: " . $wpdb->last_error);
        } else {
            error_log("✅ کیف پول به‌روزرسانی شد");
            error_log("📈 ردیف‌های تأثیرگرفته: " . $wpdb->rows_affected);
        }
    }
    
    // ۴. ثبت تراکنش
    $transaction_desc = "پورسانت زیرمجموعه: $description (مبلغ اصلی: " . number_format($amount) . " تومان)";
    
    $result4 = $wpdb->insert("{$wpdb->prefix}var_transactions", array(
        'user_id' => $referrer_id,
        'amount' => $commission,
        'type' => 'referral',
        'description' => $transaction_desc,
        'status' => 'completed',
        'created_at' => current_time('mysql')
    ));
    
    if ($result4 === false) {
        error_log("❌ خطا در ثبت تراکنش: " . $wpdb->last_error);
    } else {
        error_log("✅ تراکنش ثبت شد (ID: " . $wpdb->insert_id . ")");
    }
    
    // ۵. به‌روزرسانی جدول referrals
    $result5 = $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->prefix}var_referrals 
        SET earnings = earnings + %f 
        WHERE referrer_id = %d AND referred_id = %d",
        $commission, $referrer_id, $referred_id
    ));
    
    if ($result5 === false) {
        error_log("❌ خطا در به‌روزرسانی جدول referrals: " . $wpdb->last_error);
    } else {
        error_log("✅ جدول referrals به‌روزرسانی شد");
    }
    
    error_log("🎉 عملیات پورسانت با موفقیت تکمیل شد");
    return $commission;
}
    
    /**
     * تولید لینک referral برای کاربر
     */
    public function generate_referral_link($user_id) {
    $user = get_user_by('id', $user_id);
    if (!$user) {
        return '';
    }
    
    $referral_code = $user_id;
    
    // آدرس صفحه ثبت نام دلخواه شما
    $custom_register_page = 'http://poulino.ir/user-register.php'; // آدرس صفحه ثبت نام خود را وارد کنید
    // یا اگر در وردپرس هستید:
    // $custom_register_page = get_permalink(123); // 123 = ID صفحه ثبت نام
    
    $url = add_query_arg('ref', $referral_code, $custom_register_page);
    return $url;
}

    
    /**
     * دریافت اطلاعات زیرمجموعه‌های کاربر
     */
    public function get_user_referrals($user_id) {
        global $wpdb;
        
        return $wpdb->get_results($wpdb->prepare(
            "SELECT r.*, u.user_login, u.display_name, 
                    u.user_registered, w.balance as referred_balance
             FROM {$wpdb->prefix}var_referrals r
             LEFT JOIN {$wpdb->users} u ON r.referred_id = u.ID
             LEFT JOIN {$wpdb->prefix}var_wallets w ON r.referred_id = w.user_id
             WHERE r.referrer_id = %d AND r.status = 'active'
             ORDER BY r.created_at DESC",
            $user_id
        ));
    }
    
    /**
     * دریافت آمار referral کاربر
     */
    public function get_user_referral_stats($user_id) {
        global $wpdb;
        
        $stats = array(
            'total_referrals' => 0,
            'total_earnings' => 0,
            'active_referrals' => 0,
            'today_earnings' => 0
        );
        
        // تعداد کل زیرمجموعه‌ها
        $stats['total_referrals'] = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}var_referrals WHERE referrer_id = %d AND status = 'active'",
            $user_id
        ));
        
        // مجموع درآمدهای referral
        $stats['total_earnings'] = $wpdb->get_var($wpdb->prepare(
            "SELECT SUM(earnings) FROM {$wpdb->prefix}var_referrals WHERE referrer_id = %d",
            $user_id
        )) ?: 0;
        
        // تعداد زیرمجموعه‌های فعال (کاربرانی که حداقل یک ویدیو دیده‌اند)
        $stats['active_referrals'] = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT r.referred_id) 
             FROM {$wpdb->prefix}var_referrals r
             INNER JOIN {$wpdb->prefix}var_video_views vv ON r.referred_id = vv.user_id
             WHERE r.referrer_id = %d AND r.status = 'active'",
            $user_id
        )) ?: 0;
        
        // درآمد امروز از referral
        $today = date('Y-m-d');
        $stats['today_earnings'] = $wpdb->get_var($wpdb->prepare(
            "SELECT SUM(re.amount) 
             FROM {$wpdb->prefix}var_referral_earnings re
             WHERE re.referrer_id = %d AND DATE(re.created_at) = %s",
            $user_id, $today
        )) ?: 0;
        
        return $stats;
    }
    
    // ==================== اصلاح تابع ajax_complete_video برای اضافه کردن referral ====================
    
    public function ajax_track_video() {
    if (!is_user_logged_in()) {
        wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
    }
    
    if (!wp_verify_nonce($_POST['nonce'], 'var_frontend_nonce')) {
        wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
    }
    
    $user_id = get_current_user_id();
    $video_id = intval($_POST['video_id']);
    $duration = intval($_POST['duration']);
    
    global $wpdb;
    
    // بررسی آیا قبلاً در 24 ساعت گذشته این ویدیو را کامل دیده است
    $last_24_hours = date('Y-m-d H:i:s', strtotime('-24 hours'));
    $already_completed = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views 
        WHERE user_id = %d AND video_id = %d AND created_at >= %s AND is_completed = 1",
        $user_id, $video_id, $last_24_hours
    ));
    
    if ($already_completed > 0) {
        wp_send_json_error(array(
            'message' => __('شما در 24 ساعت گذشته این ویدیو را تماشا کرده‌اید.', 'video-ads-rewards'),
            'code' => 'already_watched'
        ));
    }
    
    $today = date('Y-m-d');
    
    // ایجاد یا به‌روزرسانی رکورد
    $existing = $wpdb->get_row($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}var_video_views 
        WHERE user_id = %d AND video_id = %d AND view_date = %s",
        $user_id, $video_id, $today
    ));
    
    if ($existing) {
        $wpdb->update(
            "{$wpdb->prefix}var_video_views",
            array(
                'watch_time' => $duration,
                'updated_at' => current_time('mysql')
            ),
            array('id' => $existing->id)
        );
    } else {
        $wpdb->insert("{$wpdb->prefix}var_video_views", array(
            'user_id' => $user_id,
            'video_id' => $video_id,
            'view_date' => $today,
            'watch_time' => $duration,
            'created_at' => current_time('mysql'),
            'updated_at' => current_time('mysql')
        ));
    }
    
    wp_send_json_success();
}
        
        public function ajax_complete_video() {
    if (!is_user_logged_in()) {
        wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
    }
    
    if (!wp_verify_nonce($_POST['nonce'], 'var_frontend_nonce')) {
        wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
    }
    
    $user_id = get_current_user_id();
    $video_id = intval($_POST['video_id']);
    $watch_time = intval($_POST['duration']);
    
    global $wpdb;
    
    $video = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_videos WHERE id = %d",
        $video_id
    ));
    
    if (!$video) {
        wp_send_json_error(array('message' => __('ویدیو یافت نشد.', 'video-ads-rewards')));
    }
    
    // بررسی 24 ساعت گذشته
    $last_24_hours = date('Y-m-d H:i:s', strtotime('-24 hours'));
    $views_last_24h = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views 
        WHERE user_id = %d AND video_id = %d AND created_at >= %s AND is_completed = 1",
        $user_id, $video_id, $last_24_hours
    ));
    
    if ($views_last_24h >= 1) {
        wp_send_json_error(array(
            'message' => __('شما در 24 ساعت گذشته این ویدیو را تماشا کرده‌اید. لطفاً 24 ساعت صبر کنید.', 'video-ads-rewards'),
            'code' => 'limit_reached'
        ));
    }
    
    $completion_percentage = get_option('var_completion_percentage', 90);
    $video_duration = !empty($video->duration) ? intval($video->duration) : 60;
    if ($video_duration <= 0) {
        $video_duration = 60;
    }
    
    $completion_rate = ($watch_time / $video_duration) * 100;
    
    if ($completion_rate < $completion_percentage) {
        wp_send_json_error(array(
            'message' => sprintf(__('برای دریافت پاداش باید حداقل %d%% ویدیو را تماشا کنید. درصد تماشای شما: %.1f%%', 'video-ads-rewards'), 
                $completion_percentage, $completion_rate)
        ));
    }
    
    // 1. پرداخت پاداش به کاربر
    $wallet = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
        $user_id
    ));
    
    if (!$wallet) {
        $wpdb->insert("{$wpdb->prefix}var_wallets", array('user_id' => $user_id));
        $current_balance = 0;
        $total_earned = 0;
    } else {
        $current_balance = floatval($wallet->balance);
        $total_earned = floatval($wallet->total_earned);
    }
    
    $reward = floatval($video->reward);
    $new_balance = $current_balance + $reward;
    $new_total_earned = $total_earned + $reward;
	// اعمال ضریب پلن
$user_plan = $this->get_user_plan($user_id);
$reward = $reward * $user_plan['video_reward_multiplier'];
    
    $wpdb->update(
        "{$wpdb->prefix}var_wallets",
        array(
            'balance' => $new_balance,
            'total_earned' => $new_total_earned
        ),
        array('user_id' => $user_id)
    );
    
    $wpdb->insert("{$wpdb->prefix}var_transactions", array(
        'user_id' => $user_id,
        'amount' => $reward,
        'type' => 'credit',
        'description' => sprintf(__('پاداش تماشای ویدیو: %s', 'video-ads-rewards'), $video->title),
        'status' => 'completed',
        'created_at' => current_time('mysql')
    ));
    
    $today = date('Y-m-d');
    
    // به‌روزرسانی رکورد بازدید
    $wpdb->update(
        "{$wpdb->prefix}var_video_views",
        array(
            'is_completed' => 1,
            'reward_earned' => $reward,
            'watch_time' => $watch_time,
            'updated_at' => current_time('mysql')
        ),
        array(
            'user_id' => $user_id,
            'video_id' => $video_id,
            'view_date' => $today
        )
    );
    
    if ($wpdb->rows_affected == 0) {
        $wpdb->insert("{$wpdb->prefix}var_video_views", array(
            'user_id' => $user_id,
            'video_id' => $video_id,
            'view_date' => $today,
            'watch_time' => $watch_time,
            'is_completed' => 1,
            'reward_earned' => $reward,
            'created_at' => current_time('mysql'),
            'updated_at' => current_time('mysql')
        ));
    }
    
    $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->prefix}var_videos 
        SET views_count = views_count + 1,
            total_rewards = total_rewards + %f
        WHERE id = %d",
        $reward, $video_id
    ));
    
    // ========== بخش جدید: پرداخت پورسانت به معرف ==========
error_log("🔄 پرداخت پورسانت به معرف‌های کاربر $user_id");

// پرداخت به همه معرف‌ها
$total_commission = $this->pay_commission_to_all_referrers_simple(
    $user_id,                    // کاربری که ویدیو دیده
    $reward,                     // مبلغی که کاربر دریافت کرده
    'video_view',                // نوع فعالیت
    $video_id,                   // ID ویدیو
    sprintf('تماشای ویدیو: %s', $video->title)
);

if ($total_commission !== false) {
    error_log("🎉 پورسانت پرداخت شد: " . number_format($total_commission) . " تومان");
}
// ========== پایان بخش پورسانت ==========
    // ========== پایان بخش جدید ==========
    
    wp_send_json_success(array(
        'message' => sprintf(__('پاداش %s تومان به کیف پول شما اضافه شد.', 'video-ads-rewards'), number_format($reward)),
        'new_balance' => $new_balance,
        'reward' => $reward
    ));
}
    
    // ==================== اصلاح تابع ajax_approve_deposit برای اضافه کردن referral ====================
    
    public function ajax_approve_deposit() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('شما مجوز انجام این کار را ندارید.', 'video-ads-rewards')));
        }
        
        if (!wp_verify_nonce($_POST['nonce'], 'var_admin_nonce')) {
            wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
        }
        
        $transaction_id = intval($_POST['transaction_id']);
        $user_id = intval($_POST['user_id']);
        
        global $wpdb;
        
        $transaction = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}var_transactions WHERE id = %d",
            $transaction_id
        ));
        
        if (!$transaction || $transaction->status != 'pending' || $transaction->type != 'deposit') {
            wp_send_json_error(array('message' => __('تراکنش نامعتبر است.', 'video-ads-rewards')));
        }
        
        // به‌روزرسانی وضعیت تراکنش
        $wpdb->update(
            "{$wpdb->prefix}var_transactions",
            array('status' => 'completed'),
            array('id' => $transaction_id)
        );
        
        // به‌روزرسانی کیف پول کاربر
        $wallet = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
            $user_id
        ));
        
        if ($wallet) {
            $new_balance = floatval($wallet->balance) + floatval($transaction->amount);
            $new_total_deposited = floatval($wallet->total_deposited) + floatval($transaction->amount);
            
            $wpdb->update(
                "{$wpdb->prefix}var_wallets",
                array(
                    'balance' => $new_balance,
                    'total_deposited' => $new_total_deposited,
                    'last_updated' => current_time('mysql')
                ),
                array('user_id' => $user_id)
            );
        }
        
        // ========== بخش جدید: اضافه کردن پورسانت به معرف ==========
        // پیدا کردن معرف کاربر
         error_log("🔄 شروع بررسی پورسانت برای واریز");
    
    // پیدا کردن معرف کاربر
    $referral = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_referrals 
        WHERE referred_id = %d AND status = 'active'",
        $user_id
    ));
    
    if ($referral) {
        error_log("✅ زیرمجموعه پیدا شد!");
        error_log("👤 معرف: " . $referral->referrer_id);
        error_log("👤 زیرمجموعه: " . $referral->referred_id);
        error_log("💵 مبلغ واریز: " . $transaction->amount . " تومان");
        
        // فراخوانی تابع پورسانت
        $commission = $this->add_referral_earning(
            $referral->referrer_id,          // معرف
            $user_id,                        // زیرمجموعه
            floatval($transaction->amount),  // مبلغ
            'deposit',                       // نوع
            $transaction_id,                 // ID تراکنش
            sprintf('واریز توسط زیرمجموعه: %s تومان', number_format($transaction->amount))
        );
        
        if ($commission !== false) {
            error_log("💰 پورسانت پرداخت شد: " . $commission . " تومان");
            
            // ایمیل به معرف (اختیاری)
            $this->send_commission_notification($referral->referrer_id, $commission, $user_id);
        } else {
            error_log("❌ خطا در پرداخت پورسانت");
        }
    } else {
        error_log("ℹ️ این کاربر زیرمجموعه کسی نیست");
    }
    // ========== پایان بخش پورسانت ==========
    
    
        // ========== پایان بخش جدید ==========
        
        wp_send_json_success(array(
            'message' => __('درخواست واریز با موفقیت تایید شد.', 'video-ads-rewards')
        ));
    }
    
    // ==================== شورت‌کد جدید برای نمایش سیستم زیرمجموعه‌گیری ====================
    
    public function shortcode_referral_system() {
        if (!is_user_logged_in()) {
            return $this->render_login_message();
        }
        
        $user_id = get_current_user_id();
        $user = wp_get_current_user();
        
        // تولید لینک referral
        $referral_link = $this->generate_referral_link($user_id);
        $referral_code = $user_id;
        
        // دریافت آمار referral
        $stats = $this->get_user_referral_stats($user_id);
        
        // دریافت لیست زیرمجموعه‌ها
        $referrals = $this->get_user_referrals($user_id);
        
        // دریافت تاریخچه درآمدهای referral
        global $wpdb;
        $referral_earnings = $wpdb->get_results($wpdb->prepare(
            "SELECT re.*, u.user_login as referred_username, u.display_name as referred_name
             FROM {$wpdb->prefix}var_referral_earnings re
             LEFT JOIN {$wpdb->users} u ON re.referred_id = u.ID
             WHERE re.referrer_id = %d
             ORDER BY re.created_at DESC
             LIMIT 20",
            $user_id
        ));
        
        ob_start();
        ?>
        <div class="var-referral-system">
            <div class="var-referral-header">
                <h2><?php _e('سیستم زیرمجموعه‌گیری', 'video-ads-rewards'); ?></h2>
                <p class="var-referral-description">
                    <?php _e('با معرفی دوستان خود به سایت، از تمامی فعالیت‌های مالی آن‌ها درصدی به عنوان پورسانت دریافت کنید.', 'video-ads-rewards'); ?>
                </p>
            </div>
            
            <div class="var-referral-stats">
                <div class="var-stat-card">
                    <div class="var-stat-icon">👥</div>
                    <div class="var-stat-content">
                        <h3><?php echo number_format($stats['total_referrals']); ?></h3>
                        <p><?php _e('کل زیرمجموعه‌ها', 'video-ads-rewards'); ?></p>
                    </div>
                </div>
                
                <div class="var-stat-card">
                    <div class="var-stat-icon">💰</div>
                    <div class="var-stat-content">
                        <h3><?php echo number_format($stats['total_earnings']); ?></h3>
                        <p><?php _e('درآمد کل از زیرمجموعه', 'video-ads-rewards'); ?></p>
                    </div>
                </div>
                
                <div class="var-stat-card">
                    <div class="var-stat-icon">✅</div>
                    <div class="var-stat-content">
                        <h3><?php echo number_format($stats['active_referrals']); ?></h3>
                        <p><?php _e('زیرمجموعه‌های فعال', 'video-ads-rewards'); ?></p>
                    </div>
                </div>
                
                <div class="var-stat-card">
                    <div class="var-stat-icon">📅</div>
                    <div class="var-stat-content">
                        <h3><?php echo number_format($stats['today_earnings']); ?></h3>
                        <p><?php _e('درآمد امروز', 'video-ads-rewards'); ?></p>
                    </div>
                </div>
            </div>
            
            <div class="var-referral-link-section">
                <div class="var-referral-link-card">
                    <h3><?php _e('لینک معرفی شما', 'video-ads-rewards'); ?></h3>
                    <p class="var-rate-info">
                        <?php printf(__('نرخ پورسانت: %d%% از تمامی فعالیت‌های مالی زیرمجموعه‌های شما', 'video-ads-rewards'), VAR_REFERRAL_RATE); ?>
                    </p>
                    
                    <div class="var-link-container">
                        <input type="text" id="var-referral-link" value="<?php echo esc_url($referral_link); ?>" readonly class="var-referral-input">
                        <button class="var-btn var-copy-btn" data-clipboard-target="#var-referral-link">
                            <?php _e('کپی لینک', 'video-ads-rewards'); ?>
                        </button>
                    </div>
                    
                    <div class="var-referral-code">
                        <p><?php _e('کد معرفی شما:', 'video-ads-rewards'); ?> <strong><?php echo $referral_code; ?></strong></p>
                    </div>
                    
                    <div class="var-share-buttons">
                        <button class="var-btn var-share-btn var-share-telegram" data-link="<?php echo esc_url($referral_link); ?>">
                            <i class="var-icon">📱</i> <?php _e('اشتراک در تلگرام', 'video-ads-rewards'); ?>
                        </button>
                        <button class="var-btn var-share-btn var-share-whatsapp" data-link="<?php echo esc_url($referral_link); ?>">
                            <i class="var-icon">📲</i> <?php _e('اشتراک در واتساپ', 'video-ads-rewards'); ?>
                        </button>
                    </div>
                </div>
                
                <div class="var-referral-instructions">
                    <h4><?php _e('نحوه عملکرد سیستم:', 'video-ads-rewards'); ?></h4>
                    <ol>
                        <li><?php _e('لینک معرفی خود را برای دوستانتان ارسال کنید.', 'video-ads-rewards'); ?></li>
                        <li><?php _e('دوستان شما باید با کلیک روی لینک شما ثبت نام کنند.', 'video-ads-rewards'); ?></li>
                        <li><?php printf(__('شما %d%% از تمامی درآمدهای زیرمجموعه‌های خود را دریافت می‌کنید.', 'video-ads-rewards'), VAR_REFERRAL_RATE); ?></li>
                        <li><?php _e('پورسانت شما به صورت خودکار به کیف پول شما اضافه می‌شود.', 'video-ads-rewards'); ?></li>
                    </ol>
                </div>
            </div>
            
            <div class="var-referrals-list">
                <h3><?php _e('زیرمجموعه‌های شما', 'video-ads-rewards'); ?></h3>
                
                <?php if (!empty($referrals)): ?>
                    <div class="var-table-responsive">
                        <table class="var-referrals-table">
                            <thead>
                                <tr>
                                    <th><?php _e('کاربر', 'video-ads-rewards'); ?></th>
                                    <th><?php _e('تاریخ عضویت', 'video-ads-rewards'); ?></th>
                                    <th><?php _e('موجودی زیرمجموعه', 'video-ads-rewards'); ?></th>
                                    <th><?php _e('درآمد شما از این کاربر', 'video-ads-rewards'); ?></th>
                                    <th><?php _e('وضعیت', 'video-ads-rewards'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($referrals as $ref): ?>
                                    <tr>
                                        <td>
                                            <div class="var-user-info">
                                                <strong><?php echo esc_html($ref->display_name ?: $ref->user_login); ?></strong>
                                            </div>
                                        </td>
                                        <td><?php echo date_i18n('Y/m/d', strtotime($ref->user_registered)); ?></td>
                                        <td><?php echo number_format(floatval($ref->referred_balance)); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                        <td class="var-earnings-cell">
                                            <span class="var-earnings-amount"><?php echo number_format(floatval($ref->earnings)); ?></span> <?php _e('تومان', 'video-ads-rewards'); ?>
                                        </td>
                                        <td>
                                            <span class="var-status-badge var-status-active">
                                                <?php _e('فعال', 'video-ads-rewards'); ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="var-no-referrals">
                        <p><?php _e('هنوز زیرمجموعه‌ای ندارید. لینک معرفی خود را با دوستانتان به اشتراک بگذارید.', 'video-ads-rewards'); ?></p>
                    </div>
                <?php endif; ?>
            </div>
            
            <div class="var-referral-earnings">
                <h3><?php _e('تاریخچه درآمدهای زیرمجموعه', 'video-ads-rewards'); ?></h3>
                
                <?php if (!empty($referral_earnings)): ?>
                    <div class="var-table-responsive">
                        <table class="var-earnings-table">
                            <thead>
                                <tr>
                                    <th><?php _e('تاریخ', 'video-ads-rewards'); ?></th>
                                    <th><?php _e('زیرمجموعه', 'video-ads-rewards'); ?></th>
                                    <th><?php _e('مبلغ', 'video-ads-rewards'); ?></th>
                                    <th><?php _e('منبع', 'video-ads-rewards'); ?></th>
                                    <th><?php _e('توضیحات', 'video-ads-rewards'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($referral_earnings as $earning): ?>
                                    <tr>
                                        <td><?php echo date_i18n('Y/m/d H:i', strtotime($earning->created_at)); ?></td>
                                        <td>
                                            <?php echo esc_html($earning->referred_name ?: $earning->referred_username); ?>
                                        </td>
                                        <td class="var-amount-positive">+<?php echo number_format(floatval($earning->amount)); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                        <td>
                                            <?php 
                                            $source_types = array(
                                                'video_view' => __('تماشای ویدیو', 'video-ads-rewards'),
                                                'deposit' => __('واریز وجه', 'video-ads-rewards'),
                                                'manual' => __('دستی', 'video-ads-rewards')
                                            );
                                            echo $source_types[$earning->source_type] ?? $earning->source_type;
                                            ?>
                                        </td>
                                        <td><?php echo esc_html($earning->description); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="var-no-earnings">
                        <p><?php _e('هنوز درآمدی از سیستم زیرمجموعه‌گیری نداشته‌اید.', 'video-ads-rewards'); ?></p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <style>
        .var-referral-system {
            padding: 20px;
            max-width: 1200px;
            margin: 0 auto;
        }
        
        .var-referral-header {
            text-align: center;
            margin-bottom: 40px;
        }
        
        .var-referral-description {
            color: #666;
            font-size: 16px;
            max-width: 800px;
            margin: 10px auto 0;
        }
        
        .var-referral-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 40px;
        }
        
        .var-stat-card {
            background: white;
            border-radius: 12px;
            padding: 25px;
            display: flex;
            align-items: center;
            gap: 20px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
            transition: transform 0.3s ease;
        }
        
        .var-stat-card:hover {
            transform: translateY(-5px);
        }
        
        .var-stat-icon {
            font-size: 40px;
            width: 60px;
            height: 60px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border-radius: 50%;
        }
        
        .var-stat-content h3 {
            margin: 0 0 5px 0;
            font-size: 28px;
            color: #333;
        }
        
        .var-stat-content p {
            margin: 0;
            color: #666;
            font-size: 14px;
        }
        
        .var-referral-link-section {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 30px;
            margin-bottom: 40px;
        }
        
        @media (max-width: 768px) {
            .var-referral-link-section {
                grid-template-columns: 1fr;
            }
        }
        
        .var-referral-link-card {
            background: white;
            border-radius: 12px;
            padding: 30px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        }
        
        .var-referral-link-card h3 {
            margin-top: 0;
            color: #333;
            border-bottom: 2px solid #f0f0f0;
            padding-bottom: 15px;
            margin-bottom: 20px;
        }
        
        .var-rate-info {
            background: #e7f3ff;
            border: 1px solid #b3d7ff;
            border-radius: 8px;
            padding: 12px 15px;
            color: #004085;
            margin-bottom: 20px;
            font-size: 14px;
        }
        
        .var-link-container {
            display: flex;
            gap: 10px;
            margin-bottom: 20px;
        }
        
        .var-referral-input {
            flex: 1;
            padding: 12px 15px;
            border: 2px solid #ddd;
            border-radius: 8px;
            font-size: 14px;
            background: #f8f9fa;
        }
        
        .var-copy-btn {
            background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
            color: white;
            border: none;
            padding: 12px 20px;
            border-radius: 8px;
            cursor: pointer;
            font-weight: bold;
            white-space: nowrap;
        }
        
        .var-referral-code {
            background: #f8f9fa;
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 20px;
            text-align: center;
        }
        
        .var-referral-code p {
            margin: 0;
        }
        
        .var-referral-code strong {
            font-size: 18px;
            color: #0073aa;
        }
        
        .var-share-buttons {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }
        
        .var-share-btn {
            flex: 1;
            padding: 12px 15px;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            font-weight: bold;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-width: 150px;
        }
        
        .var-share-telegram {
            background: #0088cc;
            color: white;
        }
        
        .var-share-whatsapp {
            background: #25D366;
            color: white;
        }
        
        .var-referral-instructions {
            background: white;
            border-radius: 12px;
            padding: 30px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        }
        
        .var-referral-instructions h4 {
            margin-top: 0;
            color: #333;
            border-bottom: 2px solid #f0f0f0;
            padding-bottom: 15px;
            margin-bottom: 20px;
        }
        
        .var-referral-instructions ol {
            margin: 0;
            padding-right: 20px;
        }
        
        .var-referral-instructions li {
            margin-bottom: 10px;
            color: #555;
            line-height: 1.6;
        }
        
        .var-referrals-list,
        .var-referral-earnings {
            background: white;
            border-radius: 12px;
            padding: 30px;
            margin-bottom: 30px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        }
        
        .var-referrals-list h3,
        .var-referral-earnings h3 {
            margin-top: 0;
            color: #333;
            border-bottom: 2px solid #f0f0f0;
            padding-bottom: 15px;
            margin-bottom: 20px;
        }
        
        .var-table-responsive {
            overflow-x: auto;
        }
        
        .var-referrals-table,
        .var-earnings-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 600px;
        }
        
        .var-referrals-table th,
        .var-referrals-table td,
        .var-earnings-table th,
        .var-earnings-table td {
            padding: 12px 15px;
            border-bottom: 1px solid #eee;
            text-align: right;
        }
        
        .var-referrals-table th,
        .var-earnings-table th {
            background: #f8f9fa;
            font-weight: 600;
            color: #495057;
        }
        
        .var-user-info {
            display: flex;
            flex-direction: column;
        }
        
        .var-user-info small {
            color: #666;
            font-size: 12px;
            margin-top: 3px;
        }
        
        .var-earnings-cell {
            font-weight: bold;
            color: #28a745;
        }
        
        .var-status-badge {
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }
        
        .var-status-active {
            background: #d4edda;
            color: #155724;
        }
        
        .var-amount-positive {
            color: #28a745;
            font-weight: bold;
        }
        
        .var-no-referrals,
        .var-no-earnings {
            text-align: center;
            padding: 40px 20px;
            color: #6c757d;
            border: 2px dashed #dee2e6;
            border-radius: 8px;
        }
        
        .var-btn {
            padding: 10px 20px;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            font-weight: bold;
            transition: all 0.3s ease;
            text-decoration: none;
            display: inline-block;
        }
        
        .var-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(0,0,0,0.2);
        }
        </style>
        
        <script>
        jQuery(document).ready(function($) {
            // کپی کردن لینک
            $('.var-copy-btn').on('click', function() {
                var input = $('#var-referral-link');
                input.select();
                document.execCommand('copy');
                
                var originalText = $(this).text();
                $(this).text('لینک کپی شد!');
                
                setTimeout(function() {
                    $('.var-copy-btn').text(originalText);
                }, 2000);
            });
            
            // اشتراک در تلگرام
            $('.var-share-telegram').on('click', function() {
                var link = $(this).data('link');
                var text = encodeURIComponent('به سیستم تبلیغات ویدیویی ما بپیوندید و درآمد کسب کنید!\n' + link);
                window.open('https://t.me/share/url?url=' + link + '&text=' + text, '_blank');
            });
            
            // اشتراک در واتساپ
            $('.var-share-whatsapp').on('click', function() {
                var link = $(this).data('link');
                var text = encodeURIComponent('به سیستم تبلیغات ویدیویی ما بپیوندید و درآمد کسب کنید!\n' + link);
                window.open('https://wa.me/?text=' + text, '_blank');
            });
            
            // استفاده از Clipboard.js اگر موجود باشد
            if (typeof ClipboardJS !== 'undefined') {
                new ClipboardJS('.var-copy-btn');
            }
        });
        </script>
        <?php
        return ob_get_clean();
    }
    
    // ==================== افزودن منو و صفحه ادمین برای مدیریت سیستم زیرمجموعه‌گیری ====================
    
    public function add_admin_menu() {
        add_menu_page(
            __('سیستم تبلیغات ویدیویی', 'video-ads-rewards'),
            __('ویدیو ادز', 'video-ads-rewards'),
            'manage_options',
            'video-ads-rewards',
            array($this, 'admin_dashboard'),
            'dashicons-video-alt3',
            30
        );
		add_submenu_page(
    'video-ads-rewards',
    __('گزارش ویدیو', 'video-ads-rewards'),
    __('گزارش ویدیو', 'video-ads-rewards'),
    'manage_options',
    'var-video-report',
    array($this, 'admin_video_report')
);
        
        add_submenu_page(
            'video-ads-rewards',
            __('داشبورد', 'video-ads-rewards'),
            __('داشبورد', 'video-ads-rewards'),
            'manage_options',
            'video-ads-rewards',
            array($this, 'admin_dashboard')
        );
        
        add_submenu_page(
            'video-ads-rewards',
            __('مدیریت ویدیوها', 'video-ads-rewards'),
            __('ویدیوها', 'video-ads-rewards'),
            'manage_options',
            'var-videos',
            array($this, 'admin_videos')
        );
        
        add_submenu_page(
            'video-ads-rewards',
            __('مدیریت کیف پول‌ها', 'video-ads-rewards'),
            __('کیف پول‌ها', 'video-ads-rewards'),
            'manage_options',
            'var-wallets',
            array($this, 'admin_wallets')
        );
        
        // منوی جدید برای مدیریت زیرمجموعه‌ها
        add_submenu_page(
            'video-ads-rewards',
            __('مدیریت زیرمجموعه‌ها', 'video-ads-rewards'),
            __('زیرمجموعه‌ها', 'video-ads-rewards'),
            'manage_options',
            'var-referrals',
            array($this, 'admin_referrals')
        );
        
        add_submenu_page(
            'video-ads-rewards',
            __('تراکنش‌ها', 'video-ads-rewards'),
            __('تراکنش‌ها', 'video-ads-rewards'),
            'manage_options',
            'var-transactions',
            array($this, 'admin_transactions')
        );
        
        add_submenu_page(
            'video-ads-rewards',
            __('آمار بازدیدها', 'video-ads-rewards'),
            __('آمار بازدید', 'video-ads-rewards'),
            'manage_options',
            'var-stats',
            array($this, 'admin_stats')
        );
        
        add_submenu_page(
            'video-ads-rewards',
            __('تنظیمات', 'video-ads-rewards'),
            __('تنظیمات', 'video-ads-rewards'),
            'manage_options',
            'var-settings',
            array($this, 'admin_settings')
        );
		add_submenu_page(
    'video-ads-rewards',
    __('مدیریت پلن‌ها', 'video-ads-rewards'),
    __('پلن‌ها', 'video-ads-rewards'),
    'manage_options',
    'var-plans',
    array($this, 'admin_plans')
);
add_submenu_page(
        'video-ads-rewards',
        __('تست پلن‌ها', 'video-ads-rewards'),
        __('تست', 'video-ads-rewards'),
        'manage_options',
        'var-test',
        array($this, 'admin_test_page')
    );
    }
	
    
    /**
     * صفحه ادمین برای مدیریت زیرمجموعه‌ها
     */
    public function admin_referrals() {
        global $wpdb;
        
        $current_page = isset($_GET['paged']) ? intval($_GET['paged']) : 1;
        $per_page = 20;
        $offset = ($current_page - 1) * $per_page;
        
        $user_id = isset($_GET['user_id']) ? intval($_GET['user_id']) : 0;
        $search = isset($_GET['search']) ? sanitize_text_field($_GET['search']) : '';
        
        // ساخت شرط WHERE
        $where_clauses = array('1=1');
        $where_params = array();
        
        if ($user_id > 0) {
            $where_clauses[] = 'r.referrer_id = %d';
            $where_params[] = $user_id;
        }
        
        if ($search) {
            $where_clauses[] = '(u1.user_login LIKE %s OR u1.display_name LIKE %s OR u1.user_email LIKE %s OR u2.user_login LIKE %s OR u2.display_name LIKE %s OR u2.user_email LIKE %s)';
            $search_term = '%' . $wpdb->esc_like($search) . '%';
            $where_params[] = $search_term;
            $where_params[] = $search_term;
            $where_params[] = $search_term;
            $where_params[] = $search_term;
            $where_params[] = $search_term;
            $where_params[] = $search_term;
        }
        
        $where = 'WHERE ' . implode(' AND ', $where_clauses);
        
        // شمارش کل رکوردها
        $count_query = "SELECT COUNT(*) FROM {$wpdb->prefix}var_referrals r
                        LEFT JOIN {$wpdb->users} u1 ON r.referrer_id = u1.ID
                        LEFT JOIN {$wpdb->users} u2 ON r.referred_id = u2.ID
                        $where";
        
        if (!empty($where_params)) {
            $count_query = $wpdb->prepare($count_query, $where_params);
        }
        
        $total_referrals = $wpdb->get_var($count_query);
        $total_pages = ceil($total_referrals / $per_page);
        
        // دریافت لیست زیرمجموعه‌ها
        $query = "SELECT r.*, 
                         u1.user_login as referrer_username, 
                         u1.display_name as referrer_name,
                         u1.user_email as referrer_email,
                         u2.user_login as referred_username,
                         u2.display_name as referred_name,
                         u2.user_email as referred_email,
                         u2.user_registered as referred_registered,
                         w.balance as referred_balance
                  FROM {$wpdb->prefix}var_referrals r
                  LEFT JOIN {$wpdb->users} u1 ON r.referrer_id = u1.ID
                  LEFT JOIN {$wpdb->users} u2 ON r.referred_id = u2.ID
                  LEFT JOIN {$wpdb->prefix}var_wallets w ON r.referred_id = w.user_id
                  $where
                  ORDER BY r.created_at DESC
                  LIMIT %d, %d";
        
        $where_params[] = $offset;
        $where_params[] = $per_page;
        
        $query = $wpdb->prepare($query, $where_params);
        $referrals = $wpdb->get_results($query);
        
        // آمار کلی
        $total_stats = array(
            'total_referrals' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_referrals"),
            'total_earnings' => $wpdb->get_var("SELECT SUM(earnings) FROM {$wpdb->prefix}var_referrals") ?: 0,
            'active_referrals' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_referrals WHERE status = 'active'"),
            'today_referrals' => $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}var_referrals WHERE DATE(created_at) = %s",
                date('Y-m-d')
            ))
        );
        
        ?>
        <div class="wrap">
            <h1><?php _e('مدیریت سیستم زیرمجموعه‌گیری', 'video-ads-rewards'); ?></h1>
            
            <div class="var-referral-stats-cards">
                <div class="var-stat-card">
                    <h3><?php echo number_format($total_stats['total_referrals']); ?></h3>
                    <p><?php _e('کل زیرمجموعه‌ها', 'video-ads-rewards'); ?></p>
                </div>
                
                <div class="var-stat-card">
                    <h3><?php echo number_format($total_stats['total_earnings']); ?></h3>
                    <p><?php _e('کل پورسانت پرداختی', 'video-ads-rewards'); ?></p>
                </div>
                
                <div class="var-stat-card">
                    <h3><?php echo number_format($total_stats['active_referrals']); ?></h3>
                    <p><?php _e('زیرمجموعه‌های فعال', 'video-ads-rewards'); ?></p>
                </div>
                
                <div class="var-stat-card">
                    <h3><?php echo number_format($total_stats['today_referrals']); ?></h3>
                    <p><?php _e('ثبت‌نام‌های امروز', 'video-ads-rewards'); ?></p>
                </div>
            </div>
            
            <div class="var-admin-section">
                <div class="var-filters">
                    <form method="get" action="<?php echo admin_url('admin.php'); ?>">
                        <input type="hidden" name="page" value="var-referrals">
                        
                        <div class="var-filter-row">
                            <?php if ($user_id > 0): 
                                $user = get_user_by('id', $user_id);
                                if ($user): ?>
                                    <div class="var-filter-group">
                                        <label><?php _e('نمایش زیرمجموعه‌های:', 'video-ads-rewards'); ?></label>
                                        <div class="var-current-user">
                                            <strong><?php echo esc_html($user->display_name ?: $user->user_login); ?></strong>
                                            <a href="<?php echo admin_url('admin.php?page=var-referrals'); ?>" class="var-remove-filter">
                                                <?php _e('حذف فیلتر', 'video-ads-rewards'); ?>
                                            </a>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            <?php endif; ?>
                            
                            <div class="var-filter-group">
                                <label><?php _e('جستجو:', 'video-ads-rewards'); ?></label>
                                <input type="text" name="search" placeholder="<?php _e('نام کاربر، ایمیل...', 'video-ads-rewards'); ?>" 
                                       value="<?php echo esc_attr($search); ?>">
                            </div>
                            
                            <div class="var-filter-group">
                                <button type="submit" class="button button-primary"><?php _e('جستجو', 'video-ads-rewards'); ?></button>
                                <a href="<?php echo admin_url('admin.php?page=var-referrals'); ?>" class="button">
                                    <?php _e('نمایش همه', 'video-ads-rewards'); ?>
                                </a>
                            </div>
                        </div>
                    </form>
                </div>
                
                <div class="var-admin-card">
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th><?php _e('ID', 'video-ads-rewards'); ?></th>
                                <th><?php _e('معرف', 'video-ads-rewards'); ?></th>
                                <th><?php _e('زیرمجموعه', 'video-ads-rewards'); ?></th>
                                <th><?php _e('تاریخ ثبت', 'video-ads-rewards'); ?></th>
                                <th><?php _e('موجودی زیرمجموعه', 'video-ads-rewards'); ?></th>
                                <th><?php _e('پورسانت پرداختی', 'video-ads-rewards'); ?></th>
                                <th><?php _e('وضعیت', 'video-ads-rewards'); ?></th>
                                <th><?php _e('عملیات', 'video-ads-rewards'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($referrals): ?>
                                <?php foreach ($referrals as $referral): ?>
                                    <tr>
                                        <td><?php echo $referral->id; ?></td>
                                        <td>
                                            <a href="<?php echo admin_url('admin.php?page=var-referrals&user_id=' . $referral->referrer_id); ?>">
                                                <strong><?php echo esc_html($referral->referrer_name ?: $referral->referrer_username); ?></strong>
                                            </a>
                                            <br><small><?php echo esc_html($referral->referrer_email); ?></small>
                                            <br><small>ID: <?php echo $referral->referrer_id; ?></small>
                                        </td>
                                        <td>
                                            <a href="<?php echo admin_url('user-edit.php?user_id=' . $referral->referred_id); ?>" target="_blank">
                                                <strong><?php echo esc_html($referral->referred_name ?: $referral->referred_username); ?></strong>
                                            </a>
                                            <br><small><?php echo esc_html($referral->referred_email); ?></small>
                                            <br><small><?php echo date_i18n('Y/m/d', strtotime($referral->referred_registered)); ?></small>
                                        </td>
                                        <td><?php echo date_i18n('Y/m/d H:i', strtotime($referral->created_at)); ?></td>
                                        <td><?php echo number_format(floatval($referral->referred_balance)); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                        <td class="var-amount-positive"><?php echo number_format(floatval($referral->earnings)); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                        <td>
                                            <span class="var-status-badge var-status-<?php echo $referral->status; ?>">
                                                <?php echo $referral->status == 'active' ? __('فعال', 'video-ads-rewards') : __('غیرفعال', 'video-ads-rewards'); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <button class="button button-small var-toggle-referral" 
                                                    data-id="<?php echo $referral->id; ?>" 
                                                    data-status="<?php echo $referral->status; ?>">
                                                <?php echo $referral->status == 'active' ? __('غیرفعال', 'video-ads-rewards') : __('فعال', 'video-ads-rewards'); ?>
                                            </button>
                                            <a href="<?php echo admin_url('admin.php?page=var-transactions&user_id=' . $referral->referrer_id); ?>" 
                                               class="button button-small" target="_blank">
                                                <?php _e('تراکنش‌های معرف', 'video-ads-rewards'); ?>
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="8" class="var-no-data">
                                        <?php _e('هیچ زیرمجموعه‌ای یافت نشد.', 'video-ads-rewards'); ?>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                    
                    <?php if ($total_pages > 1): ?>
                        <div class="var-pagination">
                            <?php
                            echo paginate_links(array(
                                'base' => add_query_arg('paged', '%#%'),
                                'format' => '',
                                'prev_text' => __('&laquo; قبلی', 'video-ads-rewards'),
                                'next_text' => __('بعدی &raquo;', 'video-ads-rewards'),
                                'total' => $total_pages,
                                'current' => $current_page
                            ));
                            ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        
        <style>
        .var-referral-stats-cards {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin: 30px 0;
        }
        
        .var-referral-stats-cards .var-stat-card {
            background: white;
            border-radius: 8px;
            padding: 20px;
            text-align: center;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .var-referral-stats-cards .var-stat-card h3 {
            font-size: 28px;
            color: #0073aa;
            margin: 0 0 10px 0;
        }
        
        .var-referral-stats-cards .var-stat-card p {
            color: #666;
            margin: 0;
        }
        
        .var-current-user {
            background: #e7f3ff;
            border: 1px solid #b3d7ff;
            border-radius: 6px;
            padding: 8px 12px;
            display: inline-block;
        }
        
        .var-remove-filter {
            margin-right: 10px;
            font-size: 12px;
            color: #dc3545;
            text-decoration: none;
        }
        
        .var-status-badge {
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: bold;
        }
        
        .var-status-active {
            background: #d4edda;
            color: #155724;
        }
        
        .var-status-inactive {
            background: #f8d7da;
            color: #721c24;
        }
        
        .var-amount-positive {
            color: #28a745;
            font-weight: bold;
        }
        </style>
        
        <script>
        jQuery(document).ready(function($) {
            // تغییر وضعیت referral
            $('.var-toggle-referral').on('click', function() {
                var button = $(this);
                var referralId = button.data('id');
                var currentStatus = button.data('status');
                var newStatus = currentStatus === 'active' ? 'inactive' : 'active';
                
                if (!confirm('آیا مطمئن هستید که می‌خواهید وضعیت این زیرمجموعه را تغییر دهید؟')) {
                    return;
                }
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'var_toggle_referral',
                        referral_id: referralId,
                        status: newStatus,
                        nonce: '<?php echo wp_create_nonce("var_admin_nonce"); ?>'
                    },
                    beforeSend: function() {
                        button.prop('disabled', true).text('در حال پردازش...');
                    },
                    success: function(response) {
                        if (response.success) {
                            button.data('status', newStatus);
                            button.text(newStatus === 'active' ? 'غیرفعال' : 'فعال');
                            
                            var statusBadge = button.closest('tr').find('.var-status-badge');
                            statusBadge.removeClass('var-status-active var-status-inactive').addClass('var-status-' + newStatus);
                            statusBadge.text(newStatus === 'active' ? 'فعال' : 'غیرفعال');
                            
                            alert('وضعیت زیرمجموعه با موفقیت تغییر کرد.');
                        } else {
                            alert(response.data.message || 'خطا در تغییر وضعیت');
                        }
                    },
                    error: function() {
                        alert('خطا در ارتباط با سرور');
                    },
                    complete: function() {
                        button.prop('disabled', false);
                    }
                });
            });
        });
        </script>
        <?php
    }
    
    // ==================== اضافه کردن Ajax action برای مدیریت زیرمجموعه‌ها ====================
    
    private function register_ajax_actions() {
        // Ajax actions برای ادمین (موجود)
		add_action('wp_ajax_add_referrer', array($this, 'ajax_add_referrer_handler'));
add_action('wp_ajax_nopriv_add_referrer', array($this, 'ajax_nopriv_add_referrer_handler'));
 add_action('wp_ajax_var_update_profile', array($this, 'ajax_update_profile'));
    add_action('wp_ajax_nopriv_var_update_profile', array($this, 'ajax_nopriv_update_profile'));
 // Ajax action جدید برای دشبورد
    add_action('wp_ajax_var_get_user_stats', array($this, 'ajax_get_user_stats'));
    add_action('wp_ajax_nopriv_var_get_user_stats', array($this, 'ajax_nopriv_get_user_stats'));
		add_action('wp_ajax_var_export_video_report', array($this, 'ajax_export_video_report'));
		add_action('wp_ajax_nopriv_var_register', array($this, 'ajax_handle_registration'));
        add_action('wp_ajax_var_register', array($this, 'ajax_handle_registration'));
        add_action('wp_ajax_var_handle_video_upload', array($this, 'ajax_handle_video_upload'));
        add_action('wp_ajax_var_toggle_video', array($this, 'ajax_toggle_video'));
        add_action('wp_ajax_var_delete_video', array($this, 'ajax_delete_video'));
        add_action('wp_ajax_var_update_balance', array($this, 'ajax_update_balance'));
        add_action('wp_ajax_var_get_video_stats', array($this, 'ajax_get_video_stats'));
        add_action('wp_ajax_var_deposit_funds', array($this, 'ajax_deposit_funds'));
        add_action('wp_ajax_var_approve_withdrawal', array($this, 'ajax_approve_withdrawal'));
        add_action('wp_ajax_var_approve_deposit', array($this, 'ajax_approve_deposit'));
        add_action('wp_ajax_var_reject_deposit', array($this, 'ajax_reject_deposit'));
        add_action('wp_ajax_var_track_video_progress', array($this, 'ajax_track_video_progress'));
        add_action('wp_ajax_nopriv_var_track_video_progress', array($this, 'ajax_track_video_progress'));
        // Ajax actions جدید برای مدیریت زیرمجموعه‌ها
        add_action('wp_ajax_var_toggle_referral', array($this, 'ajax_toggle_referral'));
        add_action('wp_ajax_var_add_referral_earning', array($this, 'ajax_add_referral_earning'));
        add_action('wp_ajax_var_get_referral_stats', array($this, 'ajax_get_referral_stats'));
        
        // Ajax actions برای کاربران (موجود)
        add_action('wp_ajax_var_track_video', array($this, 'ajax_track_video'));
        add_action('wp_ajax_nopriv_var_track_video', array($this, 'ajax_nopriv_track_video'));
        add_action('wp_ajax_var_complete_video', array($this, 'ajax_complete_video'));
        add_action('wp_ajax_nopriv_var_complete_video', array($this, 'ajax_nopriv_complete_video'));
        add_action('wp_ajax_var_withdraw_request', array($this, 'ajax_withdraw_request'));
        add_action('wp_ajax_nopriv_var_withdraw_request', array($this, 'ajax_nopriv_withdraw_request'));
        add_action('wp_ajax_var_deposit_request', array($this, 'ajax_deposit_request'));
        add_action('wp_ajax_nopriv_var_deposit_request', array($this, 'ajax_nopriv_deposit_request'));
        add_action('wp_ajax_var_check_daily_limit', array($this, 'ajax_check_daily_limit'));
        add_action('wp_ajax_var_get_user_stats', array($this, 'ajax_get_user_stats'));
        add_action('wp_ajax_var_load_more_transactions', array($this, 'ajax_load_more_transactions'));
        add_action('wp_ajax_nopriv_var_load_more_transactions', array($this, 'ajax_nopriv_load_more_transactions'));
        add_action('wp_ajax_var_get_video_data', array($this, 'ajax_get_video_data'));
        add_action('wp_ajax_nopriv_var_get_video_data', array($this, 'ajax_nopriv_get_video_data'));
        add_action('wp_ajax_var_reset_video_session', array($this, 'ajax_reset_video_session'));
        add_action('wp_ajax_var_get_next_video', array($this, 'ajax_get_next_video'));
        add_action('wp_ajax_var_check_video_availability', array($this, 'ajax_check_video_availability'));
        
        // Ajax actions جدید برای سیستم زیرمجموعه‌گیری
        add_action('wp_ajax_var_get_referral_info', array($this, 'ajax_get_referral_info'));
		// در تابع register_ajax_actions اضافه کنید
        add_action('wp_ajax_var_purchase_plan', array($this, 'ajax_purchase_plan'));
        add_action('wp_ajax_nopriv_var_purchase_plan', array($this, 'ajax_nopriv_purchase_plan'));
		add_action('wp_ajax_var_cancel_user_plan', array($this, 'ajax_cancel_user_plan'));
		add_action('wp_ajax_var_add_test_balance', array($this, 'ajax_add_test_balance'));
        add_action('wp_ajax_var_create_wallet', array($this, 'ajax_create_wallet'));
		add_action('wp_ajax_var_test_ajax', array($this, 'ajax_test'));
add_action('wp_ajax_nopriv_var_test_ajax', array($this, 'ajax_test'));
    }
    public function ajax_nopriv_update_profile() {
    wp_send_json_error(array('message' => 'لطفاً ابتدا وارد شوید.'));
}
	public function ajax_purchase_plan() {
    if (!is_user_logged_in()) {
        wp_send_json_error(array(
            'message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards'),
            'code' => 'not_logged_in'
        ));
    }
    
    if (!wp_verify_nonce($_POST['nonce'], 'var_frontend_nonce')) {
        wp_send_json_error(array(
            'message' => __('خطای امنیتی.', 'video-ads-rewards'),
            'code' => 'security_error'
        ));
    }
    
    $user_id = get_current_user_id();
    $plan_id = sanitize_text_field($_POST['plan_id']);
    $payment_method = isset($_POST['payment_method']) ? sanitize_text_field($_POST['payment_method']) : 'wallet';
    
    error_log("🔄 درخواست خرید پلن از طریق Ajax");
    error_log("👤 User ID: $user_id");
    error_log("📋 Plan ID: $plan_id");
    
    // بررسی امکان خرید
    $purchase_check = $this->can_purchase_new_plan($user_id);
    
    if (!$purchase_check['can_purchase']) {
        wp_send_json_error(array(
            'message' => $purchase_check['reason'],
            'code' => 'active_plan_exists',
            'days_remaining' => $purchase_check['days_remaining']
        ));
    }
    
    $result = $this->purchase_plan($user_id, $plan_id, $payment_method);
    
    if ($result['success']) {
        wp_send_json_success(array(
            'message' => $result['message'],
            'expire_date' => $result['expire_date']
        ));
    } else {
        wp_send_json_error(array(
            'message' => $result['message'],
            'code' => $result['code'] ?? 'purchase_failed'
        ));
    }
}

public function ajax_nopriv_purchase_plan() {
    wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
}
    
    /**
     * Ajax action برای تغییر وضعیت referral
     */
    public function ajax_toggle_referral() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('شما مجوز انجام این کار را ندارید.', 'video-ads-rewards')));
        }
        
        if (!wp_verify_nonce($_POST['nonce'], 'var_admin_nonce')) {
            wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
        }
        
        $referral_id = intval($_POST['referral_id']);
        $status = sanitize_text_field($_POST['status']);
        
        global $wpdb;
        
        $wpdb->update(
            "{$wpdb->prefix}var_referrals",
            array('status' => $status),
            array('id' => $referral_id)
        );
        
        wp_send_json_success(array(
            'message' => __('وضعیت زیرمجموعه با موفقیت تغییر کرد.', 'video-ads-rewards')
        ));
    }
    
    /**
     * Ajax action برای دریافت اطلاعات referral کاربر
     */
    public function ajax_get_referral_info() {
        if (!is_user_logged_in()) {
            wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
        }
        
        if (!wp_verify_nonce($_POST['nonce'], 'var_frontend_nonce')) {
            wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
        }
        
        $user_id = get_current_user_id();
        
        $stats = $this->get_user_referral_stats($user_id);
        $referral_link = $this->generate_referral_link($user_id);
        
        wp_send_json_success(array(
            'stats' => $stats,
            'referral_link' => $referral_link,
            'referral_rate' => VAR_REFERRAL_RATE
        ));
    }
	public function ajax_buy_plan() {
    if (!is_user_logged_in()) {
        wp_send_json_error(array('message' => 'لطفاً وارد شوید.'));
    }
    
    if (!wp_verify_nonce($_POST['nonce'], 'var_frontend_nonce')) {
        wp_send_json_error(array('message' => 'خطای امنیتی.'));
    }
    
    $user_id = get_current_user_id();
    $plan = sanitize_text_field($_POST['plan']);
    
    // قیمت پلن‌ها
    $prices = array(
        'basic' => 50000,
        'pro' => 150000,
        'vip' => 300000
    );
    
    if (!isset($prices[$plan])) {
        wp_send_json_error(array('message' => 'پلن نامعتبر است.'));
    }
    
    $price = $prices[$plan];
    global $wpdb;
    
    // بررسی موجودی کیف پول
    $wallet = $wpdb->get_row($wpdb->prepare(
        "SELECT balance FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
        $user_id
    ));
    
    if (!$wallet) {
        wp_send_json_error(array('message' => 'کیف پول یافت نشد.'));
    }
    
    if (floatval($wallet->balance) < $price) {
        wp_send_json_error(array('message' => 'موجودی کیف پول کافی نیست.'));
    }
    
    // کسر از کیف پول
    $new_balance = floatval($wallet->balance) - $price;
    $wpdb->update(
        "{$wpdb->prefix}var_wallets",
        array('balance' => $new_balance),
        array('user_id' => $user_id)
    );
    
    // ثبت تراکنش
    $plan_names = array(
        'basic' => 'پایه',
        'pro' => 'حرفه‌ای',
        'vip' => 'VIP'
    );
    
    $plan_name = isset($plan_names[$plan]) ? $plan_names[$plan] : $plan;
    
    $wpdb->insert("{$wpdb->prefix}var_transactions", array(
        'user_id' => $user_id,
        'amount' => $price,
        'type' => 'debit',
        'description' => 'خرید پلن ' . $plan_name,
        'status' => 'completed',
        'created_at' => current_time('mysql')
    ));
    
    wp_send_json_success(array(
        'message' => 'پلن ' . $plan_name . ' با موفقیت خریداری شد! موجودی جدید: ' . number_format($new_balance) . ' تومان',
        'new_balance' => $new_balance
    ));
}

public function ajax_nopriv_buy_plan() {
    wp_send_json_error(array('message' => 'لطفاً وارد شوید.'));
}
    
    // ==================== اصلاح تابع shortcode_user_wallet برای اضافه کردن اطلاعات referral ====================
    
    public function shortcode_user_wallet() {
    if (!is_user_logged_in()) {
        return $this->render_login_message();
    }
    
    $user_id = get_current_user_id();
    $user = wp_get_current_user();
    global $wpdb;
    
    // دریافت اطلاعات کیف پول
    $wallet = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
        $user_id
    ));
    
    if (!$wallet) {
        $wpdb->insert("{$wpdb->prefix}var_wallets", array(
            'user_id' => $user_id,
            'balance' => 0,
            'total_earned' => 0,
            'total_withdrawn' => 0,
            'total_deposited' => 0,
            'referral_earnings' => 0,
            'last_updated' => current_time('mysql')
        ));
        $balance = 0;
        $total_earned = 0;
        $total_withdrawn = 0;
        $total_deposited = 0;
        $referral_earnings = 0;
    } else {
        $balance = floatval($wallet->balance);
        $total_earned = floatval($wallet->total_earned);
        $total_withdrawn = floatval($wallet->total_withdrawn);
        $total_deposited = floatval($wallet->total_deposited);
        $referral_earnings = isset($wallet->referral_earnings) ? floatval($wallet->referral_earnings) : 0;
    }
    
    // دریافت درخواست‌های واریز در انتظار
    $pending_deposits = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_transactions 
        WHERE user_id = %d 
        AND type = 'deposit' 
        AND status = 'pending'
        ORDER BY created_at DESC",
        $user_id
    ));
    
    // دریافت 10 تراکنش آخر
    $transactions = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_transactions 
        WHERE user_id = %d 
        ORDER BY created_at DESC 
        LIMIT 10",
        $user_id
    ));
    
    $minimum_withdrawal = get_option('var_minimum_withdrawal', 10000);
    $minimum_deposit = get_option('var_minimum_deposit', 10000);
    $payment_methods = get_option('var_payment_methods', "حساب بانکی\nکارت به کارت\nدرگاه آنلاین");
    $methods = explode("\n", $payment_methods);
    
    // دریافت آمار referral
    $referral_stats = $this->get_user_referral_stats($user_id);
    
    ob_start();
    ?>
    <div class="var-user-wallet">
        <div class="var-wallet-header">
            <h2><?php _e('کیف پول من', 'video-ads-rewards'); ?></h2>
            <p class="var-user-greeting">
                <?php echo sprintf(__('سلام %s', 'video-ads-rewards'), esc_html($user->display_name ?: $user->user_login)); ?>
                <br>
                <a href="<?php echo get_permalink(); ?>?page=referral" class="var-referral-link-btn">
                    <?php _e('👥 سیستم زیرمجموعه‌گیری', 'video-ads-rewards'); ?>
                </a>
            </p>
        </div>
        
        <div class="var-wallet-summary">
            <div class="var-balance-card">
                <div class="var-balance-icon">
                    <span class="dashicons dashicons-money-alt"></span>
                </div>
                <div class="var-balance-info">
                    <h3><?php _e('موجودی فعلی', 'video-ads-rewards'); ?></h3>
                    <p class="var-balance-amount"><?php echo number_format($balance); ?> <?php _e('تومان', 'video-ads-rewards'); ?></p>
                </div>
            </div>
            
            <div class="var-stats-cards">
                <div class="var-stat-card">
                    <h4><?php _e('کل درآمد', 'video-ads-rewards'); ?></h4>
                    <p><?php echo number_format($total_earned); ?> <?php _e('تومان', 'video-ads-rewards'); ?></p>
                </div>
                
                <div class="var-stat-card">
                    <h4><?php _e('کل برداشت', 'video-ads-rewards'); ?></h4>
                    <p><?php echo number_format($total_withdrawn); ?> <?php _e('تومان', 'video-ads-rewards'); ?></p>
                </div>
                
                <div class="var-stat-card">
                    <h4><?php _e('کل واریز', 'video-ads-rewards'); ?></h4>
                    <p><?php echo number_format($total_deposited); ?> <?php _e('تومان', 'video-ads-rewards'); ?></p>
                </div>
                
                <!-- کارت جدید برای نمایش درآمد از زیرمجموعه -->
                <div class="var-stat-card var-referral-earnings-card">
                    <h4><?php _e('درآمد از زیرمجموعه', 'video-ads-rewards'); ?></h4>
                    <p><?php echo number_format($referral_earnings); ?> <?php _e('تومان', 'video-ads-rewards'); ?></p>
                    <small><?php echo sprintf(__('%d زیرمجموعه فعال', 'video-ads-rewards'), $referral_stats['total_referrals']); ?></small>
                </div>
            </div>
        </div>
        
        <!-- اطلاع‌رسانی درخواست‌های در انتظار -->
        <?php if (!empty($pending_deposits)): ?>
        <div class="var-pending-deposits">
            <h3><?php _e('درخواست‌های واریز در انتظار تأیید', 'video-ads-rewards'); ?></h3>
            <div class="var-pending-list">
                <table class="var-pending-table">
                    <thead>
                        <tr>
                            <th><?php _e('تاریخ', 'video-ads-rewards'); ?></th>
                            <th><?php _e('مبلغ', 'video-ads-rewards'); ?></th>
                            <th><?php _e('روش پرداخت', 'video-ads-rewards'); ?></th>
                            <th><?php _e('توضیحات', 'video-ads-rewards'); ?></th>
                            <th><?php _e('وضعیت', 'video-ads-rewards'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pending_deposits as $deposit): 
                            $details = explode('|', $deposit->description);
                            $method = isset($details[1]) ? trim(explode(':', $details[1])[1]) : '';
                            $payment_details = isset($details[2]) ? trim(explode(':', $details[2])[1]) : '';
                        ?>
                            <tr>
                                <td><?php echo date_i18n('Y/m/d H:i', strtotime($deposit->created_at)); ?></td>
                                <td class="var-amount-positive">+<?php echo number_format($deposit->amount); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                <td><?php echo esc_html($method); ?></td>
                                <td><?php echo esc_html($payment_details); ?></td>
                                <td><span class="var-transaction-status var-status-pending"><?php _e('در انتظار تأیید', 'video-ads-rewards'); ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="var-pending-notice">
                <?php _e('درخواست‌های واریز شما در انتظار تأیید توسط مدیر می‌باشند. پس از تأیید، مبلغ به کیف پول شما اضافه خواهد شد.', 'video-ads-rewards'); ?>
            </p>
        </div>
        <?php endif; ?>
        
        <div class="var-wallet-actions">
            <div class="var-action-buttons">
                <button class="var-btn var-deposit-btn" id="var-show-deposit-form">
                    <span class="dashicons dashicons-plus"></span>
                    <?php _e('واریز وجه', 'video-ads-rewards'); ?>
                </button>
                
                <button class="var-btn var-withdraw-btn" id="var-show-withdraw-form" 
                        <?php echo ($balance < $minimum_withdrawal) ? 'disabled' : ''; ?>>
                    <span class="dashicons dashicons-minus"></span>
                    <?php _e('برداشت وجه', 'video-ads-rewards'); ?>
                </button>
                
                <?php if ($balance < $minimum_withdrawal): ?>
                    <small class="var-minimum-notice">
                        <?php echo sprintf(__('حداقل مبلغ برداشت: %s تومان', 'video-ads-rewards'), number_format($minimum_withdrawal)); ?>
                    </small>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- فرم واریز وجه -->
        <div class="var-deposit-form" id="var-deposit-form" style="display:none;">
            <h3><?php _e('واریز وجه به کیف پول', 'video-ads-rewards'); ?></h3>
            <p class="var-form-info">
                <?php _e('درخواست واریز شما پس از ثبت، توسط مدیر بررسی و تأیید خواهد شد. پس از تأیید، مبلغ به کیف پول شما اضافه می‌گردد.', 'video-ads-rewards'); ?>
            </p>
            <form id="var-deposit-request-form">
                <div class="var-form-group">
                    <label for="deposit-amount"><?php _e('مبلغ (تومان)', 'video-ads-rewards'); ?> *</label>
                    <input type="number" id="deposit-amount" name="amount" 
                           min="<?php echo $minimum_deposit; ?>" step="1000" required>
                    <small><?php echo sprintf(__('حداقل مبلغ: %s تومان', 'video-ads-rewards'), number_format($minimum_deposit)); ?></small>
                </div>
                
                <div class="var-form-group">
                    <label for="deposit-method"><?php _e('روش پرداخت', 'video-ads-rewards'); ?> *</label>
                    <select id="deposit-method" name="method" required>
                        <option value=""><?php _e('-- انتخاب کنید --', 'video-ads-rewards'); ?></option>
                        <?php foreach ($methods as $method): ?>
                            <?php if (!empty(trim($method))): ?>
                                <option value="<?php echo esc_attr(trim($method)); ?>">
                                    <?php echo esc_html(trim($method)); ?>
                                </option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="var-form-group">
                    <label for="deposit-details"><?php _e('مشخصات پرداخت', 'video-ads-rewards'); ?> *</label>
                    <textarea id="deposit-details" name="details" rows="3" required 
                              placeholder="<?php _e('مثال: شماره کارت 1234-5678-9012-3456 - بانک ملت', 'video-ads-rewards'); ?>"></textarea>
                </div>
                
                <div class="var-form-group">
                    <label for="deposit-description"><?php _e('توضیحات (اختیاری)', 'video-ads-rewards'); ?></label>
                    <textarea id="deposit-description" name="description" rows="2"></textarea>
                </div>
                
                <button type="submit" class="var-btn var-submit-btn">
                    <?php _e('ثبت درخواست واریز', 'video-ads-rewards'); ?>
                </button>
                <button type="button" class="var-btn var-cancel-btn" id="var-cancel-deposit">
                    <?php _e('انصراف', 'video-ads-rewards'); ?>
                </button>
            </form>
            <div id="var-deposit-message"></div>
        </div>
        
        <!-- فرم برداشت وجه -->
        <div class="var-withdraw-form" id="var-withdraw-form" style="display:none;">
            <h3><?php _e('درخواست برداشت از کیف پول', 'video-ads-rewards'); ?></h3>
            <form id="var-withdraw-request-form">
                <div class="var-form-group">
                    <label for="withdraw-amount"><?php _e('مبلغ (تومان)', 'video-ads-rewards'); ?> *</label>
                    <input type="number" id="withdraw-amount" name="amount" 
                           min="<?php echo $minimum_withdrawal; ?>" step="1000" 
                           max="<?php echo $balance; ?>" required>
                    <small>
                        <?php echo sprintf(__('حداقل: %s تومان - حداکثر: %s تومان', 'video-ads-rewards'), 
                            number_format($minimum_withdrawal), number_format($balance)); ?>
                    </small>
                </div>
                
                <div class="var-form-group">
                    <label for="withdraw-method"><?php _e('روش دریافت', 'video-ads-rewards'); ?> *</label>
                    <select id="withdraw-method" name="method" required>
                        <option value=""><?php _e('-- انتخاب کنید --', 'video-ads-rewards'); ?></option>
                        <?php foreach ($methods as $method): ?>
                            <?php if (!empty(trim($method))): ?>
                                <option value="<?php echo esc_attr(trim($method)); ?>">
                                    <?php echo esc_html(trim($method)); ?>
                                </option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="var-form-group">
                    <label for="withdraw-details"><?php _e('مشخصات دریافت', 'video-ads-rewards'); ?> *</label>
                    <textarea id="withdraw-details" name="details" rows="3" required 
                              placeholder="<?php _e('مثال: شماره کارت 1234-5678-9012-3456 - به نام ...', 'video-ads-rewards'); ?>"></textarea>
                </div>
                
                <div class="var-form-group">
                    <label for="withdraw-description"><?php _e('توضیحات (اختیاری)', 'video-ads-rewards'); ?></label>
                    <textarea id="withdraw-description" name="description" rows="2"></textarea>
                </div>
                
                <button type="submit" class="var-btn var-submit-btn">
                    <?php _e('ثبت درخواست برداشت', 'video-ads-rewards'); ?>
                </button>
                <button type="button" class="var-btn var-cancel-btn" id="var-cancel-withdraw">
                    <?php _e('انصراف', 'video-ads-rewards'); ?>
                </button>
            </form>
            <div id="var-withdraw-message"></div>
        </div>
        
        <!-- تاریخچه تراکنش‌ها -->
        <div class="var-transactions-history">
            <h3><?php _e('تاریخچه تراکنش‌ها', 'video-ads-rewards'); ?></h3>
            
            <div class="var-transactions-filters">
                <button class="var-filter-btn active" data-filter="all"><?php _e('همه', 'video-ads-rewards'); ?></button>
                <button class="var-filter-btn" data-filter="credit"><?php _e('واریز (پاداش)', 'video-ads-rewards'); ?></button>
                <button class="var-filter-btn" data-filter="debit"><?php _e('برداشت', 'video-ads-rewards'); ?></button>
                <button class="var-filter-btn" data-filter="deposit"><?php _e('سپرده', 'video-ads-rewards'); ?></button>
                <button class="var-filter-btn" data-filter="referral"><?php _e('زیرمجموعه', 'video-ads-rewards'); ?></button>
            </div>
            
            <div class="var-transactions-container">
                <table class="var-transactions-table">
                    <thead>
                        <tr>
                            <th><?php _e('تاریخ', 'video-ads-rewards'); ?></th>
                            <th><?php _e('نوع', 'video-ads-rewards'); ?></th>
                            <th><?php _e('مبلغ', 'video-ads-rewards'); ?></th>
                            <th><?php _e('توضیحات', 'video-ads-rewards'); ?></th>
                            <th><?php _e('وضعیت', 'video-ads-rewards'); ?></th>
                        </tr>
                    </thead>
                    <tbody id="var-transactions-list">
                        <?php if ($transactions): ?>
                            <?php foreach ($transactions as $transaction): ?>
                                <tr class="var-transaction-<?php echo $transaction->type; ?>">
                                    <td><?php echo date_i18n('Y/m/d H:i', strtotime($transaction->created_at)); ?></td>
                                    <td>
                                        <span class="var-transaction-type var-type-<?php echo $transaction->type; ?>">
                                            <?php 
                                            $type_names = array(
                                                'credit' => __('واریز (پاداش)', 'video-ads-rewards'),
                                                'debit' => __('برداشت', 'video-ads-rewards'),
                                                'deposit' => __('سپرده', 'video-ads-rewards'),
                                                'referral' => __('زیرمجموعه', 'video-ads-rewards')
                                            );
                                            echo $type_names[$transaction->type] ?? $transaction->type;
                                            ?>
                                        </span>
                                    </td>
                                    <td class="<?php echo $transaction->type == 'credit' || $transaction->type == 'deposit' || $transaction->type == 'referral' ? 'var-amount-positive' : 'var-amount-negative'; ?>">
                                        <?php echo ($transaction->type == 'credit' || $transaction->type == 'deposit' || $transaction->type == 'referral') ? '+' : '-'; ?>
                                        <?php echo number_format($transaction->amount); ?> <?php _e('تومان', 'video-ads-rewards'); ?>
                                    </td>
                                    <td><?php echo esc_html($transaction->description); ?></td>
                                    <td>
                                        <span class="var-transaction-status var-status-<?php echo $transaction->status; ?>">
                                            <?php echo $transaction->status == 'completed' ? __('تکمیل شده', 'video-ads-rewards') : 
                                                   ($transaction->status == 'pending' ? __('در انتظار', 'video-ads-rewards') : __('ناموفق', 'video-ads-rewards')); ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="5" class="var-no-transactions">
                                    <?php _e('هیچ تراکنشی یافت نشد.', 'video-ads-rewards'); ?>
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
                
                <?php
                $total_transactions = $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->prefix}var_transactions WHERE user_id = %d",
                    $user_id
                ));
                
                if ($total_transactions > 10): ?>
                    <div class="var-load-more-container">
                        <button class="var-btn var-load-more-btn" id="var-load-more-transactions" data-page="2">
                            <?php _e('بارگذاری تراکنش‌های بیشتر', 'video-ads-rewards'); ?>
                        </button>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <script>
        jQuery(document).ready(function($) {
            // نمایش فرم واریز
            $('#var-show-deposit-form').on('click', function() {
                $('#var-deposit-form').slideDown();
                $('#var-withdraw-form').slideUp();
            });
            
            // نمایش فرم برداشت
            $('#var-show-withdraw-form').on('click', function() {
                $('#var-withdraw-form').slideDown();
                $('#var-deposit-form').slideUp();
            });
            
            // مخفی کردن فرم واریز
            $('#var-cancel-deposit').on('click', function() {
                $('#var-deposit-form').slideUp();
            });
            
            // مخفی کردن فرم برداشت
            $('#var-cancel-withdraw').on('click', function() {
                $('#var-withdraw-form').slideUp();
            });
            
            // ارسال فرم واریز
            $('#var-deposit-request-form').on('submit', function(e) {
                e.preventDefault();
                
                var form = $(this);
                var formData = form.serialize();
                formData += '&action=var_deposit_request&nonce=' + var_ajax.nonce;
                
                var submitBtn = form.find('.var-submit-btn');
                var originalText = submitBtn.text();
                var messageDiv = $('#var-deposit-message');
                
                submitBtn.prop('disabled', true).text(var_ajax.strings.loading);
                messageDiv.html('');
                
                // اعتبارسنجی اولیه
                var amount = $('#deposit-amount').val();
                var minDeposit = <?php echo $minimum_deposit; ?>;
                
                if (!amount || amount < minDeposit) {
                    messageDiv.html(
                        '<div class="var-message var-message-error">' + 
                        'حداقل مبلغ واریز ' + minDeposit.toLocaleString() + ' تومان است.' + 
                        '</div>'
                    );
                    submitBtn.prop('disabled', false).text(originalText);
                    return;
                }
                
                if (!confirm(var_ajax.strings.confirm_deposit)) {
                    submitBtn.prop('disabled', false).text(originalText);
                    return;
                }
                
                $.ajax({
                    url: var_ajax.ajax_url,
                    type: 'POST',
                    data: formData,
                    success: function(response) {
                        if (response.success) {
                            messageDiv.html(
                                '<div class="var-message var-message-success">' + 
                                var_ajax.strings.deposit_pending + 
                                '</div>'
                            );
                            
                            // پاک کردن فرم
                            form[0].reset();
                            
                            setTimeout(function() {
                                $('#var-deposit-form').slideUp();
                                messageDiv.html('');
                                location.reload(); // رفرش صفحه برای نمایش درخواست جدید
                            }, 3000);
                            
                        } else {
                            messageDiv.html(
                                '<div class="var-message var-message-error">' + 
                                (response.data ? response.data.message : 'خطا در ثبت درخواست') + 
                                '</div>'
                            );
                        }
                    },
                    error: function(xhr, status, error) {
                        messageDiv.html(
                            '<div class="var-message var-message-error">' + 
                            var_ajax.strings.error + 
                            '</div>'
                        );
                    },
                    complete: function() {
                        submitBtn.prop('disabled', false).text(originalText);
                    }
                });
            });
            
            // ارسال فرم برداشت
            $('#var-withdraw-request-form').on('submit', function(e) {
                e.preventDefault();
                
                var form = $(this);
                var formData = form.serialize();
                formData += '&action=var_withdraw_request&nonce=' + var_ajax.nonce;
                
                var submitBtn = form.find('.var-submit-btn');
                var originalText = submitBtn.text();
                var messageDiv = $('#var-withdraw-message');
                
                submitBtn.prop('disabled', true).text(var_ajax.strings.loading);
                messageDiv.html('');
                
                // اعتبارسنجی اولیه
                var amount = $('#withdraw-amount').val();
                var min = <?php echo $minimum_withdrawal; ?>;
                var max = <?php echo $balance; ?>;
                
                if (!amount || amount < min || amount > max) {
                    messageDiv.html(
                        '<div class="var-message var-message-error">' + 
                        'مبلغ وارد شده باید بین ' + min.toLocaleString() + ' تا ' + max.toLocaleString() + ' تومان باشد.' + 
                        '</div>'
                    );
                    submitBtn.prop('disabled', false).text(originalText);
                    return;
                }
                
                if (!confirm(var_ajax.strings.confirm_withdraw)) {
                    submitBtn.prop('disabled', false).text(originalText);
                    return;
                }
                
                $.ajax({
                    url: var_ajax.ajax_url,
                    type: 'POST',
                    data: formData,
                    success: function(response) {
                        if (response.success) {
                            messageDiv.html(
                                '<div class="var-message var-message-success">' + 
                                (response.data ? response.data.message : 'درخواست برداشت ثبت شد') + 
                                '</div>'
                            );
                            
                            // به‌روزرسانی موجودی
                            if (response.data && response.data.new_balance !== undefined) {
                                $('.var-balance-amount').text(response.data.new_balance.toLocaleString() + ' تومان');
                                
                                // به‌روزرسانی حداکثر مبلغ برداشت
                                var withdrawAmount = $('#withdraw-amount');
                                var newMax = response.data.new_balance;
                                withdrawAmount.attr('max', newMax);
                                
                                // فعال/غیرفعال کردن دکمه برداشت
                                var withdrawBtn = $('#var-show-withdraw-form');
                                var minimum = <?php echo $minimum_withdrawal; ?>;
                                if (newMax >= minimum) {
                                    withdrawBtn.prop('disabled', false);
                                } else {
                                    withdrawBtn.prop('disabled', true);
                                }
                            }
                            
                            // پاک کردن فرم
                            form[0].reset();
                            
                            setTimeout(function() {
                                $('#var-withdraw-form').slideUp();
                                messageDiv.html('');
                            }, 3000);
                            
                            // بارگذاری مجدد تراکنش‌ها
                            loadTransactions(1, true);
                            
                        } else {
                            messageDiv.html(
                                '<div class="var-message var-message-error">' + 
                                (response.data ? response.data.message : 'خطا در ثبت درخواست') + 
                                '</div>'
                            );
                        }
                    },
                    error: function(xhr, status, error) {
                        messageDiv.html(
                            '<div class="var-message var-message-error">' + 
                            var_ajax.strings.error + 
                            '</div>'
                        );
                    },
                    complete: function() {
                        submitBtn.prop('disabled', false).text(originalText);
                    }
                });
            });
            
            // فیلتر تراکنش‌ها
            $('.var-filter-btn').on('click', function() {
                var filter = $(this).data('filter');
                
                $('.var-filter-btn').removeClass('active');
                $(this).addClass('active');
                
                // اعمال فیلتر روی جدول
                if (filter === 'all') {
                    $('.var-transactions-table tbody tr').show();
                } else {
                    $('.var-transactions-table tbody tr').hide();
                    $('.var-transaction-' + filter).show();
                }
            });
            
            // بارگذاری تراکنش‌های بیشتر
            var loadingMore = false;
            $('#var-load-more-transactions').on('click', function() {
                if (loadingMore) return;
                
                var button = $(this);
                var page = button.data('page');
                loadingMore = true;
                
                button.prop('disabled', true).text('در حال بارگذاری...');
                
                $.ajax({
                    url: var_ajax.ajax_url,
                    type: 'POST',
                    data: {
                        action: 'var_load_more_transactions',
                        page: page,
                        nonce: var_ajax.nonce
                    },
                    success: function(response) {
                        if (response.success) {
                            $('#var-transactions-list').append(response.data.html);
                            
                            if (response.data.has_more) {
                                button.data('page', page + 1);
                                button.prop('disabled', false).text('بارگذاری تراکنش‌های بیشتر');
                            } else {
                                button.hide();
                            }
                        }
                    },
                    error: function() {
                        alert('خطا در بارگذاری تراکنش‌ها');
                    },
                    complete: function() {
                        loadingMore = false;
                    }
                });
            });
            
            // تابع بارگذاری مجدد تراکنش‌ها
            function loadTransactions(page, clear) {
                if (clear) {
                    $('#var-transactions-list').html('');
                }
                
                $.ajax({
                    url: var_ajax.ajax_url,
                    type: 'POST',
                    data: {
                        action: 'var_load_more_transactions',
                        page: page,
                        nonce: var_ajax.nonce
                    },
                    success: function(response) {
                        if (response.success) {
                            $('#var-transactions-list').html(response.data.html);
                            
                            var loadMoreBtn = $('#var-load-more-transactions');
                            if (response.data.has_more) {
                                loadMoreBtn.show().data('page', 2);
                            } else {
                                loadMoreBtn.hide();
                            }
                        }
                    }
                });
            }
            
            // به‌روزرسانی خودکار موجودی
            function updateBalance() {
                $.ajax({
                    url: var_ajax.ajax_url,
                    type: 'POST',
                    data: {
                        action: 'var_get_user_stats',
                        nonce: var_ajax.nonce
                    },
                    success: function(response) {
                        if (response.success && response.data) {
                            $('.var-balance-amount').text(response.data.balance.toLocaleString() + ' تومان');
                            
                            // به‌روزرسانی دکمه برداشت
                            var withdrawBtn = $('#var-show-withdraw-form');
                            var minimum = <?php echo $minimum_withdrawal; ?>;
                            if (response.data.balance >= minimum) {
                                withdrawBtn.prop('disabled', false);
                            } else {
                                withdrawBtn.prop('disabled', true);
                            }
                        }
                    }
                });
            }
            
            // به‌روزرسانی هر 30 ثانیه
            setInterval(updateBalance, 30000);
        });
        </script>
        
        <style>
        .var-user-wallet {
            padding: 20px;
            max-width: 1200px;
            margin: 0 auto;
        }
        
        .var-wallet-header {
            text-align: center;
            margin-bottom: 30px;
        }
        
        .var-user-greeting {
            color: #666;
            font-size: 16px;
        }
        
        .var-referral-link-btn {
            display: inline-block;
            margin-top: 10px;
            padding: 8px 15px;
            background: linear-gradient(135deg, #9b59b6 0%, #8e44ad 100%);
            color: white;
            border-radius: 6px;
            text-decoration: none;
            font-size: 14px;
        }
        
        .var-referral-link-btn:hover {
            background: linear-gradient(135deg, #8e44ad 0%, #7d3c98 100%);
            color: white;
        }
        
        .var-wallet-summary {
            display: grid;
            grid-template-columns: 1fr 2fr;
            gap: 20px;
            margin-bottom: 30px;
        }
        
        @media (max-width: 768px) {
            .var-wallet-summary {
                grid-template-columns: 1fr;
            }
        }
        
        .var-balance-card {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border-radius: 12px;
            padding: 25px;
            display: flex;
            align-items: center;
            gap: 20px;
        }
        
        .var-balance-icon .dashicons {
            font-size: 48px;
            width: 48px;
            height: 48px;
        }
        
        .var-balance-info h3 {
            margin: 0 0 10px 0;
            font-size: 18px;
            opacity: 0.9;
        }
        
        .var-balance-amount {
            margin: 0;
            font-size: 32px;
            font-weight: bold;
        }
        
        .var-stats-cards {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 15px;
        }
        
        @media (min-width: 992px) {
            .var-stats-cards {
                grid-template-columns: repeat(4, 1fr);
            }
        }
        
        .var-stat-card {
            background: white;
            border-radius: 10px;
            padding: 20px;
            box-shadow: 0 3px 10px rgba(0,0,0,0.1);
        }
        
        .var-referral-earnings-card {
            border-left: 4px solid #9b59b6;
        }
        
        .var-stat-card h4 {
            margin: 0 0 10px 0;
            color: #666;
            font-size: 14px;
        }
        
        .var-stat-card p {
            margin: 0;
            font-size: 18px;
            font-weight: bold;
            color: #333;
        }
        
        .var-stat-card small {
            display: block;
            margin-top: 5px;
            color: #6c757d;
            font-size: 12px;
        }
        
        .var-pending-deposits {
            background: #fff3cd;
            border: 1px solid #ffeaa7;
            border-radius: 8px;
            padding: 20px;
            margin: 20px 0;
        }
        
        .var-pending-deposits h3 {
            margin-top: 0;
            color: #856404;
        }
        
        .var-pending-table {
            width: 100%;
            border-collapse: collapse;
            margin: 15px 0;
        }
        
        .var-pending-table th,
        .var-pending-table td {
            padding: 10px 12px;
            border-bottom: 1px solid #ffeaa7;
            text-align: right;
            font-size: 14px;
        }
        
        .var-pending-table th {
            background: #ffecb5;
            color: #856404;
            font-weight: 600;
        }
        
        .var-pending-notice {
            margin: 0;
            color: #856404;
            font-size: 14px;
            font-style: italic;
        }
        
        .var-form-info {
            background: #e7f3ff;
            border: 1px solid #b3d7ff;
            border-radius: 6px;
            padding: 12px 15px;
            color: #004085;
            margin-bottom: 20px;
            font-size: 14px;
        }
        
        .var-wallet-actions {
            margin-bottom: 30px;
            text-align: center;
        }
        
        .var-action-buttons {
            display: flex;
            gap: 15px;
            justify-content: center;
            flex-wrap: wrap;
        }
        
        .var-btn {
            padding: 12px 24px;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            font-weight: bold;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.3s ease;
            text-decoration: none;
        }
        
        .var-deposit-btn {
            background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
            color: white;
        }
        
        .var-withdraw-btn {
            background: linear-gradient(135deg, #dc3545 0%, #fd7e14 100%);
            color: white;
        }
        
        .var-withdraw-btn:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }
        
        .var-btn:hover:not(:disabled) {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(0,0,0,0.2);
        }
        
        .var-minimum-notice {
            display: block;
            width: 100%;
            margin-top: 10px;
            color: #dc3545;
            font-size: 14px;
        }
        
        .var-deposit-form,
        .var-withdraw-form {
            background: white;
            border-radius: 12px;
            padding: 30px;
            margin: 20px 0;
            box-shadow: 0 5px 20px rgba(0,0,0,0.1);
        }
        
        .var-form-group {
            margin-bottom: 20px;
        }
        
        .var-form-group label {
            display: block;
            margin-bottom: 8px;
            font-weight: 600;
            color: #333;
        }
        
        .var-form-group input,
        .var-form-group select,
        .var-form-group textarea {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid #ddd;
            border-radius: 6px;
            font-size: 14px;
        }
        
        .var-form-group textarea {
            resize: vertical;
            min-height: 80px;
        }
        
        .var-form-group small {
            display: block;
            margin-top: 5px;
            color: #666;
            font-size: 12px;
        }
        
        .var-submit-btn {
            background: #007bff;
            color: white;
            padding: 12px 30px;
        }
        
        .var-cancel-btn {
            background: #6c757d;
            color: white;
            padding: 12px 30px;
        }
        
        .var-transactions-history {
            background: white;
            border-radius: 12px;
            padding: 30px;
            margin-top: 30px;
            box-shadow: 0 5px 20px rgba(0,0,0,0.1);
        }
        
        .var-transactions-filters {
            display: flex;
            gap: 10px;
            margin-bottom: 20px;
            flex-wrap: wrap;
        }
        
        .var-filter-btn {
            padding: 8px 16px;
            border: 1px solid #ddd;
            background: white;
            border-radius: 6px;
            cursor: pointer;
            transition: all 0.3s ease;
        }
        
        .var-filter-btn.active {
            background: #007bff;
            color: white;
            border-color: #007bff;
        }
        
        .var-transactions-table {
            width: 100%;
            border-collapse: collapse;
        }
        
        .var-transactions-table th,
        .var-transactions-table td {
            padding: 12px 15px;
            border-bottom: 1px solid #eee;
            text-align: right;
        }
        
        .var-transactions-table th {
            background: #f8f9fa;
            font-weight: 600;
            color: #495057;
        }
        
        .var-transaction-type {
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: bold;
        }
        
        .var-type-credit {
            background: #d4edda;
            color: #155724;
        }
        
        .var-type-debit {
            background: #f8d7da;
            color: #721c24;
        }
        
        .var-type-deposit {
            background: #cce5ff;
            color: #004085;
        }
        
        .var-type-referral {
            background: #e6ccff;
            color: #4b0082;
        }
        
        .var-amount-positive {
            color: #28a745;
            font-weight: bold;
        }
        
        .var-amount-negative {
            color: #dc3545;
            font-weight: bold;
        }
        
        .var-transaction-status {
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: bold;
        }
        
        .var-status-completed {
            background: #d4edda;
            color: #155724;
        }
        
        .var-status-pending {
            background: #fff3cd;
            color: #856404;
        }
        
        .var-status-failed {
            background: #f8d7da;
            color: #721c24;
        }
        
        .var-no-transactions {
            text-align: center;
            color: #6c757d;
            padding: 40px !important;
        }
        
        .var-load-more-container {
            text-align: center;
            margin-top: 20px;
        }
        
        .var-load-more-btn {
            background: #6c757d;
            color: white;
        }
        
        .var-message {
            padding: 15px;
            border-radius: 8px;
            margin-top: 20px;
            font-weight: 500;
        }
        
        .var-message-success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        
        .var-message-error {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        
        .var-message-info {
            background: #cce5ff;
            color: #004085;
            border: 1px solid #b8daff;
        }
        </style>
    </div>
    <?php
    return ob_get_clean();
}
public function ajax_deposit_request() {
    // بررسی ورود کاربر
    if (!is_user_logged_in()) {
        wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
        return;
    }
    
    // بررسی nonce
    if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'var_frontend_nonce')) {
        wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
        return;
    }
    
    // بررسی پارامترهای مورد نیاز
    if (!isset($_POST['amount']) || !isset($_POST['method']) || !isset($_POST['details'])) {
        wp_send_json_error(array('message' => __('پارامترهای ورودی ناقص است.', 'video-ads-rewards')));
        return;
    }
    
    $user_id = get_current_user_id();
    $amount = floatval($_POST['amount']);
    $method = sanitize_text_field($_POST['method']);
    $details = sanitize_textarea_field($_POST['details']);
    $description = isset($_POST['description']) ? sanitize_textarea_field($_POST['description']) : '';
    
    global $wpdb;
    
    // بررسی حداقل مبلغ
    $minimum_deposit = get_option('var_minimum_deposit', 10000);
    
    if ($amount < $minimum_deposit) {
        wp_send_json_error(array(
            'message' => sprintf(__('حداقل مبلغ واریز %s تومان است.', 'video-ads-rewards'), number_format($minimum_deposit))
        ));
        return;
    }
    
    // ایجاد متن توضیحات
    $desc_text = sprintf(__('درخواست واریز: %s تومان | روش پرداخت: %s | مشخصات: %s', 'video-ads-rewards'), 
        number_format($amount), $method, $details);
    
    if (!empty($description)) {
        $desc_text .= ' | توضیحات: ' . $description;
    }
    
    // ثبت تراکنش
    $result = $wpdb->insert("{$wpdb->prefix}var_transactions", array(
        'user_id' => $user_id,
        'amount' => $amount,
        'type' => 'deposit',
        'description' => $desc_text,
        'status' => 'pending',
        'created_at' => current_time('mysql')
    ));
    
    // بررسی موفقیت ثبت
    if ($result === false) {
        wp_send_json_error(array(
            'message' => __('خطا در ثبت درخواست. لطفاً مجدداً تلاش کنید.', 'video-ads-rewards')
        ));
        return;
    }
    
    // ثبت درخواست واریز برای معرف (بعد از تأیید ادمین)
    $transaction_id = $wpdb->insert_id;
    
    // ارسال ایمیل به مدیر
    $admin_email = get_option('var_admin_email', get_option('admin_email'));
    if (get_option('var_deposit_notification', 1)) {
        $user = get_user_by('id', $user_id);
        $subject = sprintf(__('درخواست واریز جدید - %s', 'video-ads-rewards'), get_bloginfo('name'));
        $message = sprintf(__(
            "کاربر: %s (ID: %d)\nمبلغ: %s تومان\nروش پرداخت: %s\nمشخصات: %s\n\nبرای تأیید به پنل مدیریت مراجعه کنید.",
            'video-ads-rewards'
        ), $user->display_name, $user_id, number_format($amount), $method, $details);
        
        wp_mail($admin_email, $subject, $message);
    }
    
    wp_send_json_success(array(
        'message' => __('درخواست واریز شما با موفقیت ثبت شد. پس از تأیید مدیر، مبلغ به کیف پول شما اضافه خواهد شد.', 'video-ads-rewards'),
        'transaction_id' => $transaction_id
    ));
}
    
    // ==================== اضافه کردن شورت‌کد جدید به register_shortcodes ====================
    
    public function register_shortcodes() {
        add_shortcode('video_ad', array($this, 'shortcode_video_ad'));
        add_shortcode('user_wallet', array($this, 'shortcode_user_wallet'));
        add_shortcode('var_stats', array($this, 'shortcode_stats'));
        add_shortcode('video_list', array($this, 'shortcode_video_list'));
        add_shortcode('referral_system', array($this, 'shortcode_referral_system')); // شورت‌کد جدید
		add_shortcode('simple_plans', array($this, 'shortcode_simple_plans'));
		add_shortcode('ultimate_plans', array($this, 'shortcode_ultimate_plans'));
		add_shortcode('simple_plans_direct', array($this, 'shortcode_simple_plans_direct'));
		add_shortcode('add_referrer', array($this, 'shortcode_add_referrer_simple'));
		add_shortcode('manage_referrers', array($this, 'shortcode_add_multiple_referrers'));
	    add_shortcode('user_dashboard', array($this, 'shortcode_user_dashboard'));
    }
    
    // ==================== اصلاح تابع enqueue_scripts برای اضافه کردن اسکریپت‌های referral ====================
    
    public function enqueue_scripts() {
    global $post;
    
    error_log("🔄 enqueue_scripts فراخوانی شد");
    
    // همیشه jQuery را بارگذاری کن
    wp_enqueue_script('jquery');
    
    if (is_a($post, 'WP_Post') && (has_shortcode($post->post_content, 'simple_plans') || 
        has_shortcode($post->post_content, 'video_ad') || 
        has_shortcode($post->post_content, 'user_wallet') || 
        has_shortcode($post->post_content, 'video_list') ||
        has_shortcode($post->post_content, 'referral_system'))) {
        
        error_log("📦 بارگذاری اسکریپت‌ها برای صفحه با شورت‌کد");
        
        wp_enqueue_style('var-frontend-css', VAR_PLUGIN_URL . 'assets/css/frontend.css', array(), VAR_VERSION);
        wp_enqueue_style('videojs-css', 'https://vjs.zencdn.net/8.10.0/video-js.css', array(), '8.10.0');
        wp_enqueue_script('videojs-js', 'https://vjs.zencdn.net/8.10.0/video.min.js', array(), '8.10.0', true);
        wp_enqueue_script('var-frontend-js', VAR_PLUGIN_URL . 'assets/js/frontend.js', array('jquery', 'videojs-js'), VAR_VERSION, true);
        
        // اضافه کردن Clipboard.js برای کپی کردن لینک
        wp_enqueue_script('clipboard-js', 'https://cdnjs.cloudflare.com/ajax/libs/clipboard.js/2.0.8/clipboard.min.js', array(), '2.0.8', true);
        
        $ajax_params = array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('var_frontend_nonce'),
            'user_id' => get_current_user_id(),
            'is_logged_in' => is_user_logged_in() ? 1 : 0,
            'completion_percentage' => get_option('var_completion_percentage', 90),
            'minimum_withdrawal' => get_option('var_minimum_withdrawal', 10000),
            'minimum_deposit' => get_option('var_minimum_deposit', 10000),
            'referral_rate' => VAR_REFERRAL_RATE,
            'strings' => array(
                'login_required' => __('برای استفاده از این بخش باید وارد حساب کاربری خود شوید.', 'video-ads-rewards'),
                'error' => __('خطا در برقراری ارتباط با سرور.', 'video-ads-rewards'),
                'success' => __('عملیات با موفقیت انجام شد.', 'video-ads-rewards'),
                'confirm_withdraw' => __('آیا مطمئن هستید که می‌خواهید درخواست برداشت دهید؟', 'video-ads-rewards'),
                'confirm_deposit' => __('آیا مطمئن هستید که می‌خواهید درخواست واریز دهید؟', 'video-ads-rewards'),
                'loading' => __('در حال پردازش...', 'video-ads-rewards'),
                'start_watching' => __('شروع تماشا', 'video-ads-rewards'),
                'watching' => __('در حال تماشا...', 'video-ads-rewards'),
                'get_reward' => __('دریافت پاداش', 'video-ads-rewards'),
                'reward_received' => __('پاداش دریافت شد', 'video-ads-rewards'),
                'processing' => __('در حال پردازش...', 'video-ads-rewards'),
                'next_video' => __('ویدیوی بعدی', 'video-ads-rewards'),
                'no_more_videos' => __('ویدیوی دیگری برای نمایش وجود ندارد.', 'video-ads-rewards'),
                'video_watched_24h' => __('شما در 24 ساعت گذشته این ویدیو را تماشا کرده‌اید.', 'video-ads-rewards'),
                'min_withdrawal' => __('حداقل مبلغ برداشت', 'video-ads-rewards'),
                'min_deposit' => __('حداقل مبلغ واریز', 'video-ads-rewards'),
                'enter_amount' => __('لطفا مبلغ را وارد کنید', 'video-ads-rewards'),
                'enter_description' => __('لطفا توضیحات را وارد کنید', 'video-ads-rewards'),
                'insufficient_balance' => __('موجودی شما کافی نیست', 'video-ads-rewards'),
                'deposit_pending' => __('درخواست واریز شما با موفقیت ثبت شد. پس از تأیید مدیر، مبلغ به کیف پول شما اضافه خواهد شد.', 'video-ads-rewards'),
                'link_copied' => __('لینک کپی شد!', 'video-ads-rewards'),
                'referral_info_loaded' => __('اطلاعات زیرمجموعه‌گیری بارگذاری شد.', 'video-ads-rewards')
            )
        );
        
        error_log("📊 Ajax پارامترها: " . print_r($ajax_params, true));
        
        wp_localize_script('var-frontend-js', 'var_ajax', $ajax_params);
        
        // همچنین ajaxurl گلوبال را تنظیم کن
        wp_add_inline_script('jquery', 'var ajaxurl = "' . admin_url('admin-ajax.php') . '";', 'before');
    }
}
    public function start_session() {
        if (!session_id() && !headers_sent()) {
            session_start();
        }
    }  
    public function load_textdomain() {
        load_plugin_textdomain('video-ads-rewards', false, dirname(plugin_basename(__FILE__)) . '/languages');
    }
    public function enqueue_admin_scripts($hook) {
        if (strpos($hook, 'video-ads-rewards') !== false || strpos($hook, 'var-') !== false) {
            wp_enqueue_style('var-admin-css', VAR_PLUGIN_URL . 'assets/css/admin.css', array(), VAR_VERSION);
            wp_enqueue_script('var-admin-js', VAR_PLUGIN_URL . 'assets/js/admin.js', array('jquery'), VAR_VERSION, true);
            
            wp_localize_script('var-admin-js', 'var_admin_ajax', array(
                'ajax_url' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('var_admin_nonce'),
                'strings' => array(
                    'confirm_delete' => __('آیا مطمئن هستید که می‌خواهید این مورد را حذف کنید؟', 'video-ads-rewards'),
                    'processing' => __('در حال پردازش...', 'video-ads-rewards'),
                    'error' => __('خطا در برقراری ارتباط با سرور.', 'video-ads-rewards'),
                    'success' => __('عملیات با موفقیت انجام شد.', 'video-ads-rewards'),
                    'confirm_approve' => __('آیا مطمئن هستید که می‌خواهید این درخواست را تایید کنید؟', 'video-ads-rewards'),
                    'confirm_reject' => __('آیا مطمئن هستید که می‌خواهید این درخواست را رد کنید؟', 'video-ads-rewards')
                )
            ));
        }
    }
    private function create_directories() {
        if (!file_exists($this->upload_dir)) {
            wp_mkdir_p($this->upload_dir, 0755, true);
        }
        
        $index_file = $this->upload_dir . 'index.html';
        if (!file_exists($index_file)) {
            file_put_contents($index_file, '<!-- Silence is golden -->');
        }
        
        $htaccess_file = $this->upload_dir . '.htaccess';
        if (!file_exists($htaccess_file)) {
            $htaccess_content = "Order Deny,Allow\nDeny from all\n<Files ~ \"\.(mp4|mpeg|webm|ogg|jpg|jpeg|png|gif|webp)$\">\nAllow from all\n</Files>";
            file_put_contents($htaccess_file, $htaccess_content);
        }
    }
    public function admin_dashboard() {
        global $wpdb;
        
        $total_videos = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_videos");
        $active_videos = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_videos WHERE status = 'active'");
        $total_users = $wpdb->get_var("SELECT COUNT(DISTINCT user_id) FROM {$wpdb->prefix}var_wallets");
        $total_balance = $wpdb->get_var("SELECT SUM(balance) FROM {$wpdb->prefix}var_wallets");
        $total_earned = $wpdb->get_var("SELECT SUM(total_earned) FROM {$wpdb->prefix}var_wallets");
        $total_withdrawn = $wpdb->get_var("SELECT SUM(total_withdrawn) FROM {$wpdb->prefix}var_wallets");
        
        $today = date('Y-m-d');
        $views_today = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views WHERE DATE(created_at) = %s",
            $today
        ));
        $rewards_today = $wpdb->get_var($wpdb->prepare(
            "SELECT SUM(reward_earned) FROM {$wpdb->prefix}var_video_views WHERE DATE(created_at) = %s",
            $today
        ));
        
        // آمار بازدیدهای 24 ساعت گذشته
        $last_24_hours = date('Y-m-d H:i:s', strtotime('-24 hours'));
        $views_last_24h = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views WHERE created_at >= %s",
            $last_24_hours
        ));
        
        // درخواست‌های در انتظار تأیید
        $pending_deposits = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_transactions WHERE type = 'deposit' AND status = 'pending'");
        $pending_withdrawals = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_transactions WHERE type = 'debit' AND status = 'pending'");
        
        $top_users = $wpdb->get_results(
            "SELECT w.user_id, u.user_login, u.display_name, w.balance, w.total_earned
            FROM {$wpdb->prefix}var_wallets w
            LEFT JOIN {$wpdb->users} u ON w.user_id = u.ID
            ORDER BY w.total_earned DESC
            LIMIT 5"
        );
        
        $top_videos = $wpdb->get_results(
            "SELECT v.id, v.title, v.views_count, v.total_rewards
            FROM {$wpdb->prefix}var_videos v
            WHERE v.status = 'active'
            ORDER BY v.views_count DESC
            LIMIT 5"
        );
        
        ?>
        <div class="wrap var-admin-dashboard">
            <h1><?php _e('داشبورد سیستم تبلیغات ویدیویی', 'video-ads-rewards'); ?></h1>
            
            <div class="var-stats-grid">
                <div class="var-stat-card">
                    <div class="var-stat-icon">
                        <span class="dashicons dashicons-video-alt3"></span>
                    </div>
                    <div class="var-stat-content">
                        <h3><?php echo number_format($total_videos); ?></h3>
                        <p><?php _e('کل ویدیوها', 'video-ads-rewards'); ?></p>
                        <small><?php echo sprintf(__('%d فعال', 'video-ads-rewards'), $active_videos); ?></small>
                    </div>
                </div>
                
                <div class="var-stat-card">
                    <div class="var-stat-icon">
                        <span class="dashicons dashicons-admin-users"></span>
                    </div>
                    <div class="var-stat-content">
                        <h3><?php echo number_format($total_users); ?></h3>
                        <p><?php _e('کاربران فعال', 'video-ads-rewards'); ?></p>
                    </div>
                </div>
                
                <div class="var-stat-card">
                    <div class="var-stat-icon">
                        <span class="dashicons dashicons-chart-line"></span>
                    </div>
                    <div class="var-stat-content">
                        <h3><?php echo number_format($views_last_24h); ?></h3>
                        <p><?php _e('بازدید 24 ساعت گذشته', 'video-ads-rewards'); ?></p>
                        <small><?php echo number_format($views_today); ?> <?php _e('امروز', 'video-ads-rewards'); ?></small>
                    </div>
                </div>
                
                <div class="var-stat-card">
                    <div class="var-stat-icon">
                        <span class="dashicons dashicons-money-alt"></span>
                    </div>
                    <div class="var-stat-content">
                        <h3><?php echo number_format($total_balance); ?></h3>
                        <p><?php _e('کل موجودی', 'video-ads-rewards'); ?></p>
                        <small><?php echo sprintf(__('%s برداشت شده', 'video-ads-rewards'), number_format($total_withdrawn)); ?></small>
                    </div>
                </div>
                
                <div class="var-stat-card">
                    <div class="var-stat-icon">
                        <span class="dashicons dashicons-clock"></span>
                    </div>
                    <div class="var-stat-content">
                        <h3><?php echo number_format($pending_deposits); ?></h3>
                        <p><?php _e('درخواست واریز در انتظار', 'video-ads-rewards'); ?></p>
                        <small><?php echo number_format($pending_withdrawals); ?> <?php _e('برداشت در انتظار', 'video-ads-rewards'); ?></small>
                    </div>
                </div>
            </div>
            
            <div class="var-dashboard-row">
                <div class="var-dashboard-col">
                    <div class="var-card">
                        <h3><?php _e('کاربران برتر', 'video-ads-rewards'); ?></h3>
                        <table class="wp-list-table widefat fixed striped">
                            <thead>
                                <tr>
                                    <th><?php _e('کاربر', 'video-ads-rewards'); ?></th>
                                    <th><?php _e('موجودی', 'video-ads-rewards'); ?></th>
                                    <th><?php _e('کل درآمد', 'video-ads-rewards'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($top_users as $user): ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo esc_html($user->display_name ?: $user->user_login); ?></strong>
                                        </td>
                                        <td><?php echo number_format($user->balance); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                        <td><?php echo number_format($user->total_earned); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                
                <div class="var-dashboard-col">
                    <div class="var-card">
                        <h3><?php _e('ویدیوهای پربازدید', 'video-ads-rewards'); ?></h3>
                        <table class="wp-list-table widefat fixed striped">
                            <thead>
                                <tr>
                                    <th><?php _e('ویدیو', 'video-ads-rewards'); ?></th>
                                    <th><?php _e('بازدید', 'video-ads-rewards'); ?></th>
                                    <th><?php _e('پاداش داده شده', 'video-ads-rewards'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($top_videos as $video): ?>
                                    <tr>
                                        <td><?php echo esc_html($video->title); ?></td>
                                        <td><?php echo number_format($video->views_count); ?></td>
                                        <td><?php echo number_format($video->total_rewards); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            
            <div class="var-quick-actions">
                <h3><?php _e('اقدامات سریع', 'video-ads-rewards'); ?></h3>
                <div class="var-action-buttons">
                    <a href="<?php echo admin_url('admin.php?page=var-videos'); ?>" class="button button-primary">
                        <span class="dashicons dashicons-plus"></span>
                        <?php _e('افزودن ویدیو جدید', 'video-ads-rewards'); ?>
                    </a>
                    <a href="<?php echo admin_url('admin.php?page=var-wallets'); ?>" class="button">
                        <span class="dashicons dashicons-money-alt"></span>
                        <?php _e('مدیریت کیف پول‌ها', 'video-ads-rewards'); ?>
                    </a>
                    <a href="<?php echo admin_url('admin.php?page=var-transactions&status=pending'); ?>" class="button">
                        <span class="dashicons dashicons-clock"></span>
                        <?php _e('درخواست‌های در انتظار', 'video-ads-rewards'); ?>
                    </a>
                    <a href="<?php echo admin_url('admin.php?page=var-settings'); ?>" class="button">
                        <span class="dashicons dashicons-admin-settings"></span>
                        <?php _e('تنظیمات سیستم', 'video-ads-rewards'); ?>
                    </a>
                </div>
            </div>
        </div>
        
        <style>
        .var-admin-dashboard {
            padding: 20px;
        }
        
        .var-stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
            margin: 20px 0;
        }
        
        .var-stat-card {
            background: white;
            border-radius: 8px;
            padding: 20px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            display: flex;
            align-items: center;
            gap: 15px;
        }
        
        .var-stat-icon {
            background: #0073aa;
            color: white;
            width: 50px;
            height: 50px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 24px;
        }
        
        .var-stat-content h3 {
            margin: 0 0 5px 0;
            font-size: 28px;
            color: #333;
        }
        
        .var-stat-content p {
            margin: 0 0 5px 0;
            color: #666;
            font-weight: 600;
        }
        
        .var-stat-content small {
            color: #999;
            font-size: 12px;
        }
        
        .var-dashboard-row {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(400px, 1fr));
            gap: 20px;
            margin: 30px 0;
        }
        
        .var-card {
            background: white;
            border-radius: 8px;
            padding: 20px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .var-card h3 {
            margin-top: 0;
            border-bottom: 2px solid #f0f0f0;
            padding-bottom: 10px;
        }
        
        .var-quick-actions {
            background: white;
            border-radius: 8px;
            padding: 20px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .var-action-buttons {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }
        
        .var-action-buttons .button {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        </style>
        <?php
    }
   public function admin_videos() {
        global $wpdb;
        
        if (isset($_POST['action'])) {
            if ($_POST['action'] == 'add_video' && wp_verify_nonce($_POST['var_video_nonce'], 'var_video_action')) {
                $title = sanitize_text_field($_POST['title']);
                $reward = floatval($_POST['reward']);
                $daily_limit = intval($_POST['daily_limit']);
                $duration = intval($_POST['duration']);
                $status = sanitize_text_field($_POST['status']);
                
                $wpdb->insert("{$wpdb->prefix}var_videos", array(
                    'title' => $title,
                    'reward' => $reward,
                    'daily_limit' => $daily_limit,
                    'duration' => $duration,
                    'status' => $status,
                    'created_at' => current_time('mysql'),
                    'updated_at' => current_time('mysql')
                ));
                
                $video_id = $wpdb->insert_id;
                
                if (isset($_FILES['video_file']) && $_FILES['video_file']['error'] == 0) {
                    $this->handle_video_upload($video_id, $_FILES['video_file']);
                }
                
                if (isset($_FILES['thumbnail']) && $_FILES['thumbnail']['error'] == 0) {
                    $this->handle_thumbnail_upload($video_id, $_FILES['thumbnail']);
                }
                
                echo '<div class="notice notice-success"><p>' . __('ویدیو با موفقیت اضافه شد.', 'video-ads-rewards') . '</p></div>';
            }
        }
        
        $videos = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}var_videos ORDER BY created_at DESC");
        
        ?>
        <div class="wrap">
            <h1><?php _e('مدیریت ویدیوها', 'video-ads-rewards'); ?></h1>
            
            <div class="var-admin-tabs">
                <h2 class="nav-tab-wrapper">
                    <a href="#video-list" class="nav-tab nav-tab-active"><?php _e('لیست ویدیوها', 'video-ads-rewards'); ?></a>
                    <a href="#add-video" class="nav-tab"><?php _e('افزودن ویدیو جدید', 'video-ads-rewards'); ?></a>
                </h2>
                
                <div id="video-list" class="var-tab-content active">
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th><?php _e('ID', 'video-ads-rewards'); ?></th>
                                <th><?php _e('عنوان', 'video-ads-rewards'); ?></th>
                                <th><?php _e('پاداش', 'video-ads-rewards'); ?></th>
                                <th><?php _e('محدودیت روزانه', 'video-ads-rewards'); ?></th>
                                <th><?php _e('مدت زمان', 'video-ads-rewards'); ?></th>
                                <th><?php _e('بازدید', 'video-ads-rewards'); ?></th>
                                <th><?php _e('وضعیت', 'video-ads-rewards'); ?></th>
                                <th><?php _e('فایل', 'video-ads-rewards'); ?></th>
                                <th><?php _e('تاریخ', 'video-ads-rewards'); ?></th>
                                <th><?php _e('عملیات', 'video-ads-rewards'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($videos as $video): ?>
                                <tr>
                                    <td><?php echo $video->id; ?></td>
                                    <td>
                                        <strong><?php echo esc_html($video->title); ?></strong>
                                    </td>
                                    <td><?php echo number_format($video->reward); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                    <td><?php echo $video->daily_limit; ?></td>
                                    <td><?php echo gmdate("i:s", $video->duration ?: 0); ?></td>
                                    <td><?php echo number_format($video->views_count); ?></td>
                                    <td>
                                        <span class="var-status-badge var-status-<?php echo $video->status; ?>">
                                            <?php echo $video->status == 'active' ? __('فعال', 'video-ads-rewards') : __('غیرفعال', 'video-ads-rewards'); ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?php if ($video->video_file): ?>
                                            <small><?php echo esc_html($video->video_file); ?></small>
                                            <?php if ($video->thumbnail): ?>
                                                <br><small><?php _e('تامبنیل: دارد', 'video-ads-rewards'); ?></small>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="var-no-file"><?php _e('بدون فایل', 'video-ads-rewards'); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo date_i18n('Y/m/d', strtotime($video->created_at)); ?></td>
                                    <td>
                                         <button class="button button-small var-toggle-video" data-id="<?php echo $video->id; ?>" data-status="<?php echo $video->status; ?>">
        <?php echo $video->status == 'active' ? __('غیرفعال', 'video-ads-rewards') : __('فعال', 'video-ads-rewards'); ?>
    </button>
    <button class="button button-small var-upload-video-btn" data-id="<?php echo $video->id; ?>" data-title="<?php echo esc_attr($video->title); ?>">
        <?php _e('آپلود فایل', 'video-ads-rewards'); ?>
    </button>
    <!-- افزودن دکمه گزارش -->
    <a href="<?php echo admin_url('admin.php?page=var-video-report&video_id=' . $video->id); ?>" 
       class="button button-small">
        <?php _e('گزارش کامل', 'video-ads-rewards'); ?>
    </a>
    <button class="button button-small button-danger var-delete-video" data-id="<?php echo $video->id; ?>">
        <?php _e('حذف', 'video-ads-rewards'); ?>
    </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                
                <div id="add-video" class="var-tab-content">
                    <form method="post" class="var-video-form" enctype="multipart/form-data">
                        <?php wp_nonce_field('var_video_action', 'var_video_nonce'); ?>
                        <input type="hidden" name="action" value="add_video">
                        
                        <div class="var-form-group">
                            <label for="video-title"><?php _e('عنوان ویدیو *', 'video-ads-rewards'); ?></label>
                            <input type="text" id="video-title" name="title" required class="regular-text">
                        </div>
                        
                        <div class="var-form-row">
                            <div class="var-form-group">
                                <label for="video-reward"><?php _e('مبلغ پاداش (تومان) *', 'video-ads-rewards'); ?></label>
                                <input type="number" id="video-reward" name="reward" min="0" step="100" value="1000" required>
                            </div>
                            
                            <div class="var-form-group">
                                <label for="video-daily-limit"><?php _e('محدودیت بازدید روزانه *', 'video-ads-rewards'); ?></label>
                                <input type="number" id="video-daily-limit" name="daily_limit" min="1" value="1" required>
                                <small><?php _e('تعداد دفعاتی که هر کاربر می‌تواند این ویدیو را در 24 ساعت تماشا کند', 'video-ads-rewards'); ?></small>
                            </div>
                        </div>
                        
                        <div class="var-form-row">
                            <div class="var-form-group">
                                <label for="video-duration"><?php _e('مدت زمان (ثانیه) *', 'video-ads-rewards'); ?></label>
                                <input type="number" id="video-duration" name="duration" min="1" value="60" required>
                                <small><?php _e('مدت زمان ویدیو به ثانیه', 'video-ads-rewards'); ?></small>
                            </div>
                            
                            <div class="var-form-group">
                                <label for="video-status"><?php _e('وضعیت *', 'video-ads-rewards'); ?></label>
                                <select id="video-status" name="status" required>
                                    <option value="active"><?php _e('فعال', 'video-ads-rewards'); ?></option>
                                    <option value="inactive"><?php _e('غیرفعال', 'video-ads-rewards'); ?></option>
                                </select>
                            </div>
                        </div>
                        
                        <div class="var-form-group">
                            <label for="video-file"><?php _e('فایل ویدیو (MP4)', 'video-ads-rewards'); ?></label>
                            <input type="file" id="video-file" name="video_file" accept="video/mp4,video/webm,video/ogg">
                            <small><?php printf(__('حداکثر حجم: %d مگابایت', 'video-ads-rewards'), floor(VAR_MAX_FILE_SIZE / (1024 * 1024))); ?></small>
                        </div>
                        
                        <div class="var-form-group">
                            <label for="video-thumbnail"><?php _e('تصویر پیش‌نمایش (اختیاری)', 'video-ads-rewards'); ?></label>
                            <input type="file" id="video-thumbnail" name="thumbnail" accept="image/jpeg,image/png,image/gif,image/webp">
                            <small><?php _e('فرمت‌های مجاز: JPG, PNG, GIF, WEBP', 'video-ads-rewards'); ?></small>
                        </div>
                        
                        <button type="submit" class="button button-primary">
                            <?php _e('ذخیره ویدیو', 'video-ads-rewards'); ?>
                        </button>
                    </form>
                </div>
            </div>
            
            <div id="var-upload-modal" style="display:none;">
                <div class="var-upload-modal-content">
                    <h3 id="var-upload-title"><?php _e('آپلود فایل ویدیو', 'video-ads-rewards'); ?></h3>
                    <form id="var-upload-video-form" enctype="multipart/form-data">
                        <input type="hidden" id="var-upload-video-id" name="video_id" value="">
                        <?php wp_nonce_field('var_upload_action', 'var_upload_nonce'); ?>
                        
                        <div class="var-form-group">
                            <label for="upload-video-file"><?php _e('فایل ویدیو *', 'video-ads-rewards'); ?></label>
                            <input type="file" id="upload-video-file" name="video_file" accept="video/mp4,video/webm,video/ogg" required>
                            <small><?php printf(__('حداکثر حجم: %d مگابایت', 'video-ads-rewards'), floor(VAR_MAX_FILE_SIZE / (1024 * 1024))); ?></small>
                        </div>
                        
                        <div class="var-form-group">
                            <label for="upload-thumbnail"><?php _e('تصویر پیش‌نمایش (اختیاری)', 'video-ads-rewards'); ?></label>
                            <input type="file" id="upload-thumbnail" name="thumbnail" accept="image/jpeg,image/png,image/gif,image/webp">
                            <small><?php _e('فرمت‌های مجاز: JPG, PNG, GIF, WEBP', 'video-ads-rewards'); ?></small>
                        </div>
                        
                        <button type="submit" class="button button-primary">
                            <?php _e('آپلود فایل', 'video-ads-rewards'); ?>
                        </button>
                    </form>
                    <div id="var-upload-message"></div>
                </div>
            </div>
        </div>
        
        <style>
        .var-no-file {
            color: #dc3545;
            font-style: italic;
        }
        
        .var-upload-modal-content {
            background: white;
            padding: 20px;
            border-radius: 8px;
            max-width: 500px;
            margin: 0 auto;
        }
        
        .var-status-badge {
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: bold;
        }
        
        .var-status-active {
            background: #d4edda;
            color: #155724;
        }
        
        .var-status-inactive {
            background: #f8d7da;
            color: #721c24;
        }
        
        #var-upload-modal {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
            z-index: 9999;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        </style>
        
        <script>
        jQuery(document).ready(function($) {
            $('.nav-tab').on('click', function(e) {
                e.preventDefault();
                var tabId = $(this).attr('href');
                
                $('.nav-tab').removeClass('nav-tab-active');
                $(this).addClass('nav-tab-active');
                
                $('.var-tab-content').removeClass('active');
                $(tabId).addClass('active');
            });
            
            $('.var-upload-video-btn').on('click', function() {
                var videoId = $(this).data('id');
                var videoTitle = $(this).data('title');
                
                $('#var-upload-video-id').val(videoId);
                $('#var-upload-title').text('آپلود فایل ویدیو: ' + videoTitle);
                $('#var-upload-modal').show();
            });
            
            $(document).on('click', function(e) {
                if ($(e.target).attr('id') === 'var-upload-modal') {
                    $('#var-upload-modal').hide();
                }
            });
            
            $('#var-upload-video-form').on('submit', function(e) {
                e.preventDefault();
                
                var form = $(this);
                var formData = new FormData(this);
                formData.append('action', 'var_handle_video_upload');
                formData.append('nonce', '<?php echo wp_create_nonce("var_admin_nonce"); ?>');
                
                var submitBtn = form.find('button[type="submit"]');
                var originalText = submitBtn.text();
                
                submitBtn.prop('disabled', true).text('<?php _e("در حال آپلود...", "video-ads-rewards"); ?>');
                $('#var-upload-message').html('');
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: formData,
                    processData: false,
                    contentType: false,
                    success: function(response) {
                        if (response.success) {
                            $('#var-upload-message').html(
                                '<div class="notice notice-success"><p>' + response.data.message + '</p></div>'
                            );
                            
                            setTimeout(function() {
                                location.reload();
                            }, 2000);
                        } else {
                            $('#var-upload-message').html(
                                '<div class="notice notice-error"><p>' + response.data.message + '</p></div>'
                            );
                        }
                    },
                    error: function(xhr, status, error) {
                        $('#var-upload-message').html(
                            '<div class="notice notice-error"><p><?php _e("خطا در ارتباط با سرور", "video-ads-rewards"); ?></p></div>'
                        );
                    },
                    complete: function() {
                        submitBtn.prop('disabled', false).text(originalText);
                    }
                });
            });
            
            $('.var-toggle-video').on('click', function() {
                var button = $(this);
                var videoId = button.data('id');
                var currentStatus = button.data('status');
                var newStatus = currentStatus === 'active' ? 'inactive' : 'active';
                
                if (!confirm('آیا مطمئن هستید که می‌خواهید وضعیت ویدیو را تغییر دهید؟')) {
                    return;
                }
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'var_toggle_video',
                        video_id: videoId,
                        status: newStatus,
                        nonce: '<?php echo wp_create_nonce("var_admin_nonce"); ?>'
                    },
                    beforeSend: function() {
                        button.prop('disabled', true).text('<?php _e("در حال پردازش...", "video-ads-rewards"); ?>');
                    },
                    success: function(response) {
                        if (response.success) {
                            button.data('status', newStatus);
                            button.text(newStatus === 'active' ? 'غیرفعال' : 'فعال');
                            
                            var statusBadge = button.closest('tr').find('.var-status-badge');
                            statusBadge.removeClass('var-status-active var-status-inactive').addClass('var-status-' + newStatus);
                            statusBadge.text(newStatus === 'active' ? 'فعال' : 'غیرفعال');
                            
                            alert('وضعیت ویدیو با موفقیت تغییر کرد.');
                        } else {
                            alert(response.data.message || 'خطا در تغییر وضعیت');
                        }
                    },
                    error: function() {
                        alert('خطا در ارتباط با سرور');
                    },
                    complete: function() {
                        button.prop('disabled', false);
                    }
                });
            });
            
            $('.var-delete-video').on('click', function() {
                var button = $(this);
                var videoId = button.data('id');
                
                if (!confirm('آیا مطمئن هستید که می‌خواهید این ویدیو را حذف کنید؟ این عمل قابل بازگشت نیست.')) {
                    return;
                }
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'var_delete_video',
                        video_id: videoId,
                        nonce: '<?php echo wp_create_nonce("var_admin_nonce"); ?>'
                    },
                    beforeSend: function() {
                        button.prop('disabled', true).text('<?php _e("در حال حذف...", "video-ads-rewards"); ?>');
                    },
                    success: function(response) {
                        if (response.success) {
                            button.closest('tr').fadeOut(300, function() {
                                $(this).remove();
                            });
                            alert('ویدیو با موفقیت حذف شد.');
                        } else {
                            alert(response.data.message || 'خطا در حذف ویدیو');
                        }
                    },
                    error: function() {
                        alert('خطا در ارتباط با سرور');
                    },
                    complete: function() {
                        button.prop('disabled', false).text('حذف');
                    }
                });
            });
        });
        </script>
        <?php
    }
	public function admin_video_report() {
    global $wpdb;
    
    // دریافت ID ویدیو
    $video_id = isset($_GET['video_id']) ? intval($_GET['video_id']) : 0;
    
    if (!$video_id) {
        echo '<div class="wrap"><h1>' . __('گزارش ویدیو', 'video-ads-rewards') . '</h1>';
        echo '<div class="notice notice-error"><p>' . __('ویدیو مورد نظر یافت نشد.', 'video-ads-rewards') . '</p></div>';
        echo '<p><a href="' . admin_url('admin.php?page=var-videos') . '" class="button">' . __('بازگشت به لیست ویدیوها', 'video-ads-rewards') . '</a></p></div>';
        return;
    }
    
    // دریافت اطلاعات ویدیو
    $video = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_videos WHERE id = %d",
        $video_id
    ));
    
    if (!$video) {
        echo '<div class="wrap"><h1>' . __('گزارش ویدیو', 'video-ads-rewards') . '</h1>';
        echo '<div class="notice notice-error"><p>' . __('ویدیو مورد نظر یافت نشد.', 'video-ads-rewards') . '</p></div>';
        echo '<p><a href="' . admin_url('admin.php?page=var-videos') . '" class="button">' . __('بازگشت به لیست ویدیوها', 'video-ads-rewards') . '</a></p></div>';
        return;
    }
    
    // آمار کلی ویدیو
    $total_views = $video->views_count;
    $total_rewards = $video->total_rewards;
    
    // تعداد بازدیدهای منحصر به فرد (کاربران مختلف)
    $unique_viewers = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->prefix}var_video_views WHERE video_id = %d AND is_completed = 1",
        $video_id
    ));
    
    // تعداد بازدیدهای امروز
    $today_views = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views 
         WHERE video_id = %d AND DATE(view_date) = %s",
        $video_id, date('Y-m-d')
    ));
    
    // تعداد بازدیدهای 7 روز گذشته
    $last_7_days = date('Y-m-d', strtotime('-7 days'));
    $last_7_days_views = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views 
         WHERE video_id = %d AND view_date >= %s",
        $video_id, $last_7_days
    ));
    
    // تعداد بازدیدهای 30 روز گذشته
    $last_30_days = date('Y-m-d', strtotime('-30 days'));
    $last_30_days_views = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views 
         WHERE video_id = %d AND view_date >= %s",
        $video_id, $last_30_days
    ));
    
    // 10 کاربر برتر که این ویدیو را بیشترین بار دیده‌اند
    $top_users = $wpdb->get_results($wpdb->prepare(
        "SELECT vv.user_id, u.user_login, u.display_name, u.user_email,
                COUNT(vv.id) as view_count,
                SUM(vv.reward_earned) as total_earned,
                MAX(vv.created_at) as last_view
         FROM {$wpdb->prefix}var_video_views vv
         LEFT JOIN {$wpdb->users} u ON vv.user_id = u.ID
         WHERE vv.video_id = %d AND vv.is_completed = 1
         GROUP BY vv.user_id
         ORDER BY view_count DESC
         LIMIT 10",
        $video_id
    ));
    
    // تاریخچه بازدیدهای اخیر (آخرین 50 بازدید)
    $recent_views = $wpdb->get_results($wpdb->prepare(
        "SELECT vv.*, u.user_login, u.display_name, u.user_email,
                w.balance as user_balance
         FROM {$wpdb->prefix}var_video_views vv
         LEFT JOIN {$wpdb->users} u ON vv.user_id = u.ID
         LEFT JOIN {$wpdb->prefix}var_wallets w ON vv.user_id = w.user_id
         WHERE vv.video_id = %d AND vv.is_completed = 1
         ORDER BY vv.created_at DESC
         LIMIT 50",
        $video_id
    ));
    
    // آمار بازدید روزانه (برای نمودار)
    $daily_stats = $wpdb->get_results($wpdb->prepare(
        "SELECT view_date, 
                COUNT(*) as views_count,
                SUM(reward_earned) as rewards_sum
         FROM {$wpdb->prefix}var_video_views
         WHERE video_id = %d AND is_completed = 1
         GROUP BY view_date
         ORDER BY view_date DESC
         LIMIT 30",
        $video_id
    ));
    
    // محاسبه میانگین زمان تماشا
    $avg_watch_time = $wpdb->get_var($wpdb->prepare(
        "SELECT AVG(watch_time) FROM {$wpdb->prefix}var_video_views 
         WHERE video_id = %d AND is_completed = 1 AND watch_time > 0",
        $video_id
    ));
    
    // نرخ تکمیل (درصد کاربرانی که ویدیو را کامل دیده‌اند)
    $total_attempts = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views WHERE video_id = %d",
        $video_id
    ));
    
    $completion_rate = $total_attempts > 0 ? ($total_views / $total_attempts) * 100 : 0;
    
    ?>
    <div class="wrap var-video-report">
        <h1><?php echo __('گزارش کامل ویدیو: ', 'video-ads-rewards') . esc_html($video->title); ?></h1>
        
        <div class="var-report-header">
            <div class="var-video-info">
                <p><strong>شناسه ویدیو:</strong> <?php echo $video_id; ?></p>
                <p><strong>پاداش هر بازدید:</strong> <?php echo number_format($video->reward); ?> تومان</p>
                <p><strong>مدت زمان:</strong> <?php echo gmdate("i:s", $video->duration ?: 0); ?></p>
                <p><strong>محدودیت روزانه:</strong> <?php echo $video->daily_limit; ?> بار</p>
                <p><strong>وضعیت:</strong> 
                    <span class="var-status-badge var-status-<?php echo $video->status; ?>">
                        <?php echo $video->status == 'active' ? __('فعال', 'video-ads-rewards') : __('غیرفعال', 'video-ads-rewards'); ?>
                    </span>
                </p>
            </div>
            
            <div class="var-report-actions">
                <a href="<?php echo admin_url('admin.php?page=var-videos'); ?>" class="button">
                    <span class="dashicons dashicons-arrow-right-alt"></span>
                    <?php _e('بازگشت به لیست ویدیوها', 'video-ads-rewards'); ?>
                </a>
                <a href="<?php echo admin_url('admin.php?page=var-videos&action=edit&video_id=' . $video_id); ?>" class="button button-primary">
                    <span class="dashicons dashicons-edit"></span>
                    <?php _e('ویرایش ویدیو', 'video-ads-rewards'); ?>
                </a>
                <button class="button" id="var-export-report" data-video-id="<?php echo $video_id; ?>">
                    <span class="dashicons dashicons-download"></span>
                    <?php _e('خروجی Excel', 'video-ads-rewards'); ?>
                </button>
            </div>
        </div>
        
        <!-- کارت‌های آماری -->
        <div class="var-stats-grid">
            <div class="var-stat-card var-stat-primary">
                <div class="var-stat-icon">
                    <span class="dashicons dashicons-visibility"></span>
                </div>
                <div class="var-stat-content">
                    <h3><?php echo number_format($total_views); ?></h3>
                    <p><?php _e('کل بازدیدهای کامل', 'video-ads-rewards'); ?></p>
                </div>
            </div>
            
            <div class="var-stat-card var-stat-success">
                <div class="var-stat-icon">
                    <span class="dashicons dashicons-money-alt"></span>
                </div>
                <div class="var-stat-content">
                    <h3><?php echo number_format($total_rewards); ?></h3>
                    <p><?php _e('کل پاداش پرداختی', 'video-ads-rewards'); ?></p>
                </div>
            </div>
            
            <div class="var-stat-card var-stat-info">
                <div class="var-stat-icon">
                    <span class="dashicons dashicons-admin-users"></span>
                </div>
                <div class="var-stat-content">
                    <h3><?php echo number_format($unique_viewers); ?></h3>
                    <p><?php _e('کاربران منحصر به فرد', 'video-ads-rewards'); ?></p>
                </div>
            </div>
            
            <div class="var-stat-card var-stat-warning">
                <div class="var-stat-icon">
                    <span class="dashicons dashicons-clock"></span>
                </div>
                <div class="var-stat-content">
                    <h3><?php echo $avg_watch_time ? gmdate("i:s", $avg_watch_time) : '00:00'; ?></h3>
                    <p><?php _e('میانگین زمان تماشا', 'video-ads-rewards'); ?></p>
                </div>
            </div>
        </div>
        
        <!-- آمار زمانی -->
        <div class="var-time-stats">
            <h3><?php _e('آمار زمانی', 'video-ads-rewards'); ?></h3>
            <div class="var-time-cards">
                <div class="var-time-card">
                    <h4><?php _e('امروز', 'video-ads-rewards'); ?></h4>
                    <p class="var-time-count"><?php echo number_format($today_views); ?></p>
                    <small><?php _e('بازدید', 'video-ads-rewards'); ?></small>
                </div>
                <div class="var-time-card">
                    <h4><?php _e('۷ روز گذشته', 'video-ads-rewards'); ?></h4>
                    <p class="var-time-count"><?php echo number_format($last_7_days_views); ?></p>
                    <small><?php _e('بازدید', 'video-ads-rewards'); ?></small>
                </div>
                <div class="var-time-card">
                    <h4><?php _e('۳۰ روز گذشته', 'video-ads-rewards'); ?></h4>
                    <p class="var-time-count"><?php echo number_format($last_30_days_views); ?></p>
                    <small><?php _e('بازدید', 'video-ads-rewards'); ?></small>
                </div>
                <div class="var-time-card">
                    <h4><?php _e('نرخ تکمیل', 'video-ads-rewards'); ?></h4>
                    <p class="var-time-count"><?php echo number_format($completion_rate, 1); ?>%</p>
                    <small><?php _e('درصد', 'video-ads-rewards'); ?></small>
                </div>
            </div>
        </div>
        
        <!-- کاربران برتر -->
        <div class="var-top-users-section">
            <h3><?php _e('۱۰ کاربر برتر این ویدیو', 'video-ads-rewards'); ?></h3>
            <div class="var-admin-card">
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th><?php _e('رتبه', 'video-ads-rewards'); ?></th>
                            <th><?php _e('کاربر', 'video-ads-rewards'); ?></th>
                            <th><?php _e('تعداد بازدید', 'video-ads-rewards'); ?></th>
                            <th><?php _e('کل درآمد', 'video-ads-rewards'); ?></th>
                            <th><?php _e('آخرین بازدید', 'video-ads-rewards'); ?></th>
                            <th><?php _e('عملیات', 'video-ads-rewards'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($top_users): ?>
                            <?php $rank = 1; ?>
                            <?php foreach ($top_users as $user): ?>
                                <tr>
                                    <td>
                                        <span class="var-user-rank rank-<?php echo $rank; ?>">
                                            <?php echo $rank; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <strong><?php echo esc_html($user->display_name ?: $user->user_login); ?></strong>
                                        <br><small><?php echo esc_html($user->user_email); ?></small>
                                        <br><small>ID: <?php echo $user->user_id; ?></small>
                                    </td>
                                    <td>
                                        <strong><?php echo number_format($user->view_count); ?></strong>
                                        <small><?php _e('بازدید', 'video-ads-rewards'); ?></small>
                                    </td>
                                    <td class="var-amount-positive">
                                        <?php echo number_format($user->total_earned); ?> تومان
                                    </td>
                                    <td>
                                        <?php echo date_i18n('Y/m/d H:i', strtotime($user->last_view)); ?>
                                    </td>
                                    <td>
                                        <a href="<?php echo admin_url('user-edit.php?user_id=' . $user->user_id); ?>" 
                                           class="button button-small" target="_blank">
                                            <?php _e('مشاهده پروفایل', 'video-ads-rewards'); ?>
                                        </a>
                                        <a href="<?php echo admin_url('admin.php?page=var-transactions&user_id=' . $user->user_id); ?>" 
                                           class="button button-small">
                                            <?php _e('تراکنش‌ها', 'video-ads-rewards'); ?>
                                        </a>
                                    </td>
                                </tr>
                                <?php $rank++; ?>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="6" class="var-no-data">
                                    <?php _e('هیچ بازدیدی ثبت نشده است.', 'video-ads-rewards'); ?>
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        
        <!-- تاریخچه بازدیدهای اخیر -->
        <div class="var-recent-views-section">
            <h3><?php _e('تاریخچه بازدیدهای اخیر', 'video-ads-rewards'); ?></h3>
            <div class="var-admin-card">
                <div class="var-table-responsive">
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th><?php _e('تاریخ و ساعت', 'video-ads-rewards'); ?></th>
                                <th><?php _e('کاربر', 'video-ads-rewards'); ?></th>
                                <th><?php _e('زمان تماشا', 'video-ads-rewards'); ?></th>
                                <th><?php _e('پاداش دریافتی', 'video-ads-rewards'); ?></th>
                                <th><?php _e('موجودی کاربر', 'video-ads-rewards'); ?></th>
                                <th><?php _e('جزئیات', 'video-ads-rewards'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($recent_views): ?>
                                <?php foreach ($recent_views as $view): ?>
                                    <tr>
                                        <td>
                                            <?php echo date_i18n('Y/m/d', strtotime($view->view_date)); ?>
                                            <br><small><?php echo date_i18n('H:i:s', strtotime($view->created_at)); ?></small>
                                        </td>
                                        <td>
                                            <?php if ($view->user_id): ?>
                                                <strong><?php echo esc_html($view->display_name ?: $view->user_login); ?></strong>
                                                <br><small><?php echo esc_html($view->user_email); ?></small>
                                            <?php else: ?>
                                                <em><?php _e('کاربر حذف شده', 'video-ads-rewards'); ?></em>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php echo gmdate("i:s", $view->watch_time ?: 0); ?>
                                            <br><small><?php echo number_format(($view->watch_time / $video->duration) * 100, 1); ?>%</small>
                                        </td>
                                        <td class="var-amount-positive">
                                            +<?php echo number_format($view->reward_earned); ?> تومان
                                        </td>
                                        <td>
                                            <?php echo number_format($view->user_balance ?: 0); ?> تومان
                                        </td>
                                        <td>
                                            <?php if ($view->is_completed): ?>
                                                <span class="var-status-badge var-status-completed">
                                                    <?php _e('تکمیل شده', 'video-ads-rewards'); ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="var-status-badge var-status-pending">
                                                    <?php _e('ناتمام', 'video-ads-rewards'); ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="6" class="var-no-data">
                                        <?php _e('هیچ بازدیدی ثبت نشده است.', 'video-ads-rewards'); ?>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        
        <!-- نمودار آمار روزانه -->
        <div class="var-daily-stats-section">
            <h3><?php _e('آمار بازدید روزانه (۳۰ روز گذشته)', 'video-ads-rewards'); ?></h3>
            <div class="var-admin-card">
                <div class="var-chart-container">
                    <?php if ($daily_stats): ?>
                        <div id="var-daily-stats-chart" style="height: 300px;"></div>
                    <?php else: ?>
                        <p class="var-no-data"><?php _e('داده‌ای برای نمایش وجود ندارد.', 'video-ads-rewards'); ?></p>
                    <?php endif; ?>
                </div>
                
                <?php if ($daily_stats): ?>
                <div class="var-daily-table">
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th><?php _e('تاریخ', 'video-ads-rewards'); ?></th>
                                <th><?php _e('تعداد بازدید', 'video-ads-rewards'); ?></th>
                                <th><?php _e('جمع پاداش', 'video-ads-rewards'); ?></th>
                                <th><?php _e('میانگین پاداش', 'video-ads-rewards'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($daily_stats as $stat): ?>
                                <tr>
                                    <td><?php echo date_i18n('Y/m/d', strtotime($stat->view_date)); ?></td>
                                    <td><?php echo number_format($stat->views_count); ?></td>
                                    <td class="var-amount-positive"><?php echo number_format($stat->rewards_sum); ?> تومان</td>
                                    <td><?php echo $stat->views_count > 0 ? number_format($stat->rewards_sum / $stat->views_count) : 0; ?> تومان</td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- لینک‌های مرتبط -->
        <div class="var-related-links">
            <h3><?php _e('لینک‌های مرتبط', 'video-ads-rewards'); ?></h3>
            <div class="var-link-cards">
                <a href="<?php echo admin_url('admin.php?page=var-stats'); ?>" class="var-link-card">
                    <span class="dashicons dashicons-chart-area"></span>
                    <span><?php _e('آمار کلی سیستم', 'video-ads-rewards'); ?></span>
                </a>
                <a href="<?php echo admin_url('admin.php?page=var-transactions'); ?>" class="var-link-card">
                    <span class="dashicons dashicons-list-view"></span>
                    <span><?php _e('همه تراکنش‌ها', 'video-ads-rewards'); ?></span>
                </a>
                <a href="<?php echo admin_url('admin.php?page=var-videos'); ?>" class="var-link-card">
                    <span class="dashicons dashicons-video-alt3"></span>
                    <span><?php _e('مدیریت ویدیوها', 'video-ads-rewards'); ?></span>
                </a>
            </div>
        </div>
    </div>
    
    <style>
    .var-video-report {
        padding: 20px;
    }
    
    .var-report-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        margin-bottom: 30px;
        padding: 20px;
        background: white;
        border-radius: 8px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.1);
    }
    
    .var-video-info {
        flex: 1;
    }
    
    .var-video-info p {
        margin: 5px 0;
    }
    
    .var-report-actions {
        display: flex;
        gap: 10px;
        flex-wrap: wrap;
    }
    
    .var-stats-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 20px;
        margin: 20px 0;
    }
    
    .var-stat-card {
        background: white;
        border-radius: 8px;
        padding: 20px;
        display: flex;
        align-items: center;
        gap: 15px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.1);
    }
    
    .var-stat-primary {
        border-left: 4px solid #0073aa;
    }
    
    .var-stat-success {
        border-left: 4px solid #28a745;
    }
    
    .var-stat-info {
        border-left: 4px solid #17a2b8;
    }
    
    .var-stat-warning {
        border-left: 4px solid #ffc107;
    }
    
    .var-stat-icon {
        background: #f8f9fa;
        width: 50px;
        height: 50px;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 24px;
    }
    
    .var-stat-primary .var-stat-icon {
        color: #0073aa;
        background: #e7f3ff;
    }
    
    .var-stat-success .var-stat-icon {
        color: #28a745;
        background: #d4edda;
    }
    
    .var-stat-info .var-stat-icon {
        color: #17a2b8;
        background: #d1ecf1;
    }
    
    .var-stat-warning .var-stat-icon {
        color: #ffc107;
        background: #fff3cd;
    }
    
    .var-stat-content h3 {
        margin: 0 0 5px 0;
        font-size: 28px;
        color: #333;
    }
    
    .var-stat-content p {
        margin: 0;
        color: #666;
        font-size: 14px;
    }
    
    .var-time-stats {
        background: white;
        border-radius: 8px;
        padding: 20px;
        margin: 20px 0;
        box-shadow: 0 2px 10px rgba(0,0,0,0.1);
    }
    
    .var-time-cards {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 15px;
        margin-top: 15px;
    }
    
    .var-time-card {
        text-align: center;
        padding: 15px;
        border: 1px solid #dee2e6;
        border-radius: 8px;
        transition: all 0.3s ease;
    }
    
    .var-time-card:hover {
        border-color: #0073aa;
        transform: translateY(-2px);
    }
    
    .var-time-card h4 {
        margin: 0 0 10px 0;
        color: #495057;
        font-size: 14px;
    }
    
    .var-time-count {
        margin: 0;
        font-size: 24px;
        font-weight: bold;
        color: #0073aa;
    }
    
    .var-time-card small {
        color: #6c757d;
        font-size: 12px;
    }
    
    .var-top-users-section,
    .var-recent-views-section,
    .var-daily-stats-section {
        background: white;
        border-radius: 8px;
        padding: 20px;
        margin: 20px 0;
        box-shadow: 0 2px 10px rgba(0,0,0,0.1);
    }
    
    .var-user-rank {
        display: inline-block;
        width: 30px;
        height: 30px;
        border-radius: 50%;
        background: #f8f9fa;
        color: #495057;
        text-align: center;
        line-height: 30px;
        font-weight: bold;
    }
    
    .rank-1 { background: #ffd700; color: #856404; }
    .rank-2 { background: #c0c0c0; color: #495057; }
    .rank-3 { background: #cd7f32; color: #fff; }
    
    .var-table-responsive {
        overflow-x: auto;
    }
    
    .var-chart-container {
        padding: 20px;
        background: #f8f9fa;
        border-radius: 8px;
        margin-bottom: 20px;
    }
    
    .var-daily-table {
        margin-top: 20px;
    }
    
    .var-related-links {
        background: white;
        border-radius: 8px;
        padding: 20px;
        margin: 20px 0;
        box-shadow: 0 2px 10px rgba(0,0,0,0.1);
    }
    
    .var-link-cards {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 15px;
        margin-top: 15px;
    }
    
    .var-link-card {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 15px;
        border: 1px solid #dee2e6;
        border-radius: 8px;
        text-decoration: none;
        color: #495057;
        transition: all 0.3s ease;
    }
    
    .var-link-card:hover {
        border-color: #0073aa;
        background: #e7f3ff;
        color: #0073aa;
        transform: translateY(-2px);
    }
    
    .var-link-card .dashicons {
        font-size: 20px;
    }
    
    .var-no-data {
        text-align: center;
        padding: 40px;
        color: #6c757d;
    }
    
    .var-amount-positive {
        color: #28a745;
        font-weight: bold;
    }
    
    .var-status-badge {
        padding: 4px 8px;
        border-radius: 4px;
        font-size: 12px;
        font-weight: bold;
    }
    
    .var-status-active,
    .var-status-completed {
        background: #d4edda;
        color: #155724;
    }
    
    .var-status-pending {
        background: #fff3cd;
        color: #856404;
    }
    
    .var-status-inactive {
        background: #f8d7da;
        color: #721c24;
    }
    </style>
    
    <script>
    jQuery(document).ready(function($) {
        // ایجاد نمودار با Chart.js (اگر کتابخانه موجود باشد)
        if (typeof Chart !== 'undefined' && $('#var-daily-stats-chart').length) {
            var ctx = document.getElementById('var-daily-stats-chart').getContext('2d');
            
            // آماده کردن داده‌ها
            var dates = <?php echo json_encode(array_column($daily_stats, 'view_date')); ?>;
            var views = <?php echo json_encode(array_column($daily_stats, 'views_count')); ?>;
            var rewards = <?php echo json_encode(array_column($daily_stats, 'rewards_sum')); ?>;
            
            // معکوس کردن داده‌ها (قدیمی‌ترین به جدیدترین)
            dates = dates.reverse();
            views = views.reverse();
            rewards = rewards.reverse();
            
            // فرمت تاریخ
            dates = dates.map(function(date) {
                return date.split('-').reverse().join('/').substr(0, 5);
            });
            
            // ایجاد نمودار
            var chart = new Chart(ctx, {
                type: 'line',
                data: {
                    labels: dates,
                    datasets: [{
                        label: 'تعداد بازدید',
                        data: views,
                        borderColor: '#0073aa',
                        backgroundColor: 'rgba(0, 115, 170, 0.1)',
                        borderWidth: 2,
                        fill: true,
                        tension: 0.4
                    }, {
                        label: 'مبلغ پاداش (هزار تومان)',
                        data: rewards.map(function(r) { return r / 1000; }),
                        borderColor: '#28a745',
                        backgroundColor: 'rgba(40, 167, 69, 0.1)',
                        borderWidth: 2,
                        fill: true,
                        tension: 0.4,
                        yAxisID: 'y1'
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        x: {
                            grid: {
                                display: true
                            }
                        },
                        y: {
                            beginAtZero: true,
                            title: {
                                display: true,
                                text: 'تعداد بازدید'
                            },
                            grid: {
                                borderDash: [5, 5]
                            }
                        },
                        y1: {
                            position: 'right',
                            beginAtZero: true,
                            title: {
                                display: true,
                                text: 'پاداش (هزار تومان)'
                            },
                            grid: {
                                drawOnChartArea: false
                            }
                        }
                    },
                    plugins: {
                        legend: {
                            position: 'top',
                            rtl: true
                        },
                        tooltip: {
                            rtl: true,
                            callbacks: {
                                label: function(context) {
                                    var label = context.dataset.label || '';
                                    if (label) {
                                        label += ': ';
                                    }
                                    if (context.datasetIndex === 0) {
                                        label += context.parsed.y + ' بازدید';
                                    } else {
                                        label += (context.parsed.y * 1000).toLocaleString() + ' تومان';
                                    }
                                    return label;
                                }
                            }
                        }
                    }
                }
            });
        }
        
        // صادرات گزارش به Excel
        $('#var-export-report').on('click', function() {
            var videoId = $(this).data('video-id');
            
            if (!confirm('آیا می‌خواهید گزارش این ویدیو را به صورت Excel دریافت کنید؟')) {
                return;
            }
            
            var button = $(this);
            var originalText = button.html();
            
            button.prop('disabled', true).html('<span class="dashicons dashicons-update spin"></span> در حال تولید گزارش...');
            
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'var_export_video_report',
                    video_id: videoId,
                    nonce: '<?php echo wp_create_nonce("var_admin_nonce"); ?>'
                },
                xhrFields: {
                    responseType: 'blob'
                },
                success: function(blob) {
                    var link = document.createElement('a');
                    link.href = window.URL.createObjectURL(blob);
                    link.download = 'video-report-' + videoId + '-' + new Date().toISOString().split('T')[0] + '.xlsx';
                    document.body.appendChild(link);
                    link.click();
                    document.body.removeChild(link);
                    
                    button.prop('disabled', false).html(originalText);
                },
                error: function() {
                    alert('خطا در تولید گزارش Excel');
                    button.prop('disabled', false).html(originalText);
                }
            });
        });
    });
    </script>
    <?php
}
   public function admin_wallets() {
        global $wpdb;
        
        $current_page = isset($_GET['paged']) ? intval($_GET['paged']) : 1;
        $per_page = 20;
        $offset = ($current_page - 1) * $per_page;
        
        // شمارش کل رکوردها
        $total_wallets = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_wallets");
        $total_pages = ceil($total_wallets / $per_page);
        
        // دریافت لیست کیف پول‌ها با اطلاعات کاربر
        $wallets = $wpdb->get_results(
            "SELECT w.*, u.user_login, u.display_name, u.user_email 
             FROM {$wpdb->prefix}var_wallets w
             LEFT JOIN {$wpdb->users} u ON w.user_id = u.ID
             ORDER BY w.balance DESC
             LIMIT $offset, $per_page"
        );
        
        ?>
        <div class="wrap">
            <h1><?php _e('مدیریت کیف پول‌ها', 'video-ads-rewards'); ?></h1>
            
            <div class="var-admin-section">
                <div class="var-admin-card">
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th><?php _e('کاربر', 'video-ads-rewards'); ?></th>
                                <th><?php _e('ایمیل', 'video-ads-rewards'); ?></th>
                                <th><?php _e('موجودی', 'video-ads-rewards'); ?></th>
                                <th><?php _e('کل درآمد', 'video-ads-rewards'); ?></th>
                                <th><?php _e('کل برداشت', 'video-ads-rewards'); ?></th>
                                <th><?php _e('کل واریز', 'video-ads-rewards'); ?></th>
                                <th><?php _e('آخرین به‌روزرسانی', 'video-ads-rewards'); ?></th>
                                <th><?php _e('عملیات', 'video-ads-rewards'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($wallets): ?>
                                <?php foreach ($wallets as $wallet): ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo esc_html($wallet->display_name ?: $wallet->user_login); ?></strong>
                                            <br><small>ID: <?php echo $wallet->user_id; ?></small>
                                        </td>
                                        <td><?php echo esc_html($wallet->user_email); ?></td>
                                        <td>
                                            <strong class="var-balance"><?php echo number_format($wallet->balance); ?></strong> <?php _e('تومان', 'video-ads-rewards'); ?>
                                        </td>
                                        <td><?php echo number_format($wallet->total_earned); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                        <td><?php echo number_format($wallet->total_withdrawn); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                        <td><?php echo number_format($wallet->total_deposited); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                        <td><?php echo date_i18n('Y/m/d H:i', strtotime($wallet->last_updated)); ?></td>
                                        <td>
                                            <button class="button button-small var-edit-balance" 
                                                   data-user-id="<?php echo $wallet->user_id; ?>"
                                                   data-user-name="<?php echo esc_attr($wallet->display_name ?: $wallet->user_login); ?>"
                                                   data-current-balance="<?php echo $wallet->balance; ?>">
                                                <?php _e('ویرایش موجودی', 'video-ads-rewards'); ?>
                                            </button>
                                            <a href="<?php echo admin_url('admin.php?page=var-transactions&user_id=' . $wallet->user_id); ?>" 
                                               class="button button-small">
                                                <?php _e('مشاهده تراکنش‌ها', 'video-ads-rewards'); ?>
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="8" class="var-no-data">
                                        <?php _e('هیچ کیف پولی یافت نشد.', 'video-ads-rewards'); ?>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                    
                    <?php if ($total_pages > 1): ?>
                        <div class="var-pagination">
                            <?php
                            echo paginate_links(array(
                                'base' => add_query_arg('paged', '%#%'),
                                'format' => '',
                                'prev_text' => __('&laquo; قبلی', 'video-ads-rewards'),
                                'next_text' => __('بعدی &raquo;', 'video-ads-rewards'),
                                'total' => $total_pages,
                                'current' => $current_page
                            ));
                            ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <!-- مدال ویرایش موجودی -->
            <div id="var-edit-balance-modal" style="display:none;">
                <div class="var-modal-content">
                    <h3 id="var-edit-title"><?php _e('ویرایش موجودی کیف پول', 'video-ads-rewards'); ?></h3>
                    <form id="var-edit-balance-form">
                        <input type="hidden" id="var-edit-user-id" name="user_id" value="">
                        
                        <div class="var-form-group">
                            <label for="var-current-balance"><?php _e('موجودی فعلی', 'video-ads-rewards'); ?></label>
                            <input type="text" id="var-current-balance" readonly class="regular-text">
                        </div>
                        
                        <div class="var-form-group">
                            <label for="var-new-balance"><?php _e('موجودی جدید (تومان)', 'video-ads-rewards'); ?></label>
                            <input type="number" id="var-new-balance" name="new_balance" min="0" step="1000" required class="regular-text">
                        </div>
                        
                        <div class="var-form-group">
                            <label for="var-balance-reason"><?php _e('دلیل تغییر (اختیاری)', 'video-ads-rewards'); ?></label>
                            <textarea id="var-balance-reason" name="reason" rows="3" class="large-text"></textarea>
                        </div>
                        
                        <button type="submit" class="button button-primary">
                            <?php _e('ذخیره تغییرات', 'video-ads-rewards'); ?>
                        </button>
                    </form>
                    <div id="var-edit-message"></div>
                </div>
            </div>
        </div>
        
        <style>
        .var-balance {
            color: #28a745;
            font-size: 16px;
        }
        
        .var-no-data {
            text-align: center;
            padding: 40px !important;
            color: #6c757d;
        }
        
        .var-pagination {
            text-align: center;
            margin: 20px 0;
            padding: 20px;
        }
        
        .var-pagination .page-numbers {
            padding: 5px 10px;
            margin: 0 2px;
            border: 1px solid #ddd;
            text-decoration: none;
        }
        
        .var-pagination .current {
            background: #0073aa;
            color: white;
            border-color: #0073aa;
        }
        
        #var-edit-balance-modal {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
            z-index: 9999;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        
        .var-modal-content {
            background: white;
            padding: 30px;
            border-radius: 8px;
            max-width: 500px;
            width: 90%;
            max-height: 80vh;
            overflow-y: auto;
        }
        </style>
        
        <script>
        jQuery(document).ready(function($) {
            $('.var-edit-balance').on('click', function() {
                var userId = $(this).data('user-id');
                var userName = $(this).data('user-name');
                var currentBalance = $(this).data('current-balance');
                
                $('#var-edit-user-id').val(userId);
                $('#var-edit-title').text('ویرایش موجودی کیف پول: ' + userName);
                $('#var-current-balance').val(currentBalance.toLocaleString() + ' تومان');
                $('#var-new-balance').val(currentBalance);
                $('#var-edit-message').html('');
                
                $('#var-edit-balance-modal').show();
            });
            
            $(document).on('click', function(e) {
                if ($(e.target).attr('id') === 'var-edit-balance-modal') {
                    $('#var-edit-balance-modal').hide();
                }
            });
            
            $('#var-edit-balance-form').on('submit', function(e) {
                e.preventDefault();
                
                var form = $(this);
                var formData = $(this).serialize();
                formData += '&action=var_update_balance&nonce=<?php echo wp_create_nonce("var_admin_nonce"); ?>';
                
                var submitBtn = form.find('button[type="submit"]');
                var originalText = submitBtn.text();
                
                submitBtn.prop('disabled', true).text('<?php _e("در حال ذخیره...", "video-ads-rewards"); ?>');
                $('#var-edit-message').html('');
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: formData,
                    success: function(response) {
                        if (response.success) {
                            $('#var-edit-message').html(
                                '<div class="notice notice-success"><p>' + response.data.message + '</p></div>'
                            );
                            
                            setTimeout(function() {
                                location.reload();
                            }, 2000);
                        } else {
                            $('#var-edit-message').html(
                                '<div class="notice notice-error"><p>' + response.data.message + '</p></div>'
                            );
                        }
                    },
                    error: function() {
                        $('#var-edit-message').html(
                            '<div class="notice notice-error"><p><?php _e("خطا در ارتباط با سرور", "video-ads-rewards"); ?></p></div>'
                        );
                    },
                    complete: function() {
                        submitBtn.prop('disabled', false).text(originalText);
                    }
                });
            });
        });
        </script>
        <?php
    }	
   public function admin_transactions() {
        global $wpdb;
        
        $current_page = isset($_GET['paged']) ? intval($_GET['paged']) : 1;
        $per_page = 20;
        $offset = ($current_page - 1) * $per_page;
        
        $user_id = isset($_GET['user_id']) ? intval($_GET['user_id']) : 0;
        $type_filter = isset($_GET['type']) ? sanitize_text_field($_GET['type']) : '';
        $status_filter = isset($_GET['status']) ? sanitize_text_field($_GET['status']) : '';
        $search = isset($_GET['search']) ? sanitize_text_field($_GET['search']) : '';
        
        // ساخت شرط WHERE
        $where_clauses = array();
        $where_params = array();
        
        if ($user_id > 0) {
            $where_clauses[] = 't.user_id = %d';
            $where_params[] = $user_id;
        }
        
        if ($type_filter) {
            $where_clauses[] = 't.type = %s';
            $where_params[] = $type_filter;
        }
        
        if ($status_filter) {
            $where_clauses[] = 't.status = %s';
            $where_params[] = $status_filter;
        }
        
        if ($search) {
            $where_clauses[] = '(u.user_login LIKE %s OR u.display_name LIKE %s OR u.user_email LIKE %s OR t.description LIKE %s)';
            $search_term = '%' . $wpdb->esc_like($search) . '%';
            $where_params[] = $search_term;
            $where_params[] = $search_term;
            $where_params[] = $search_term;
            $where_params[] = $search_term;
        }
        
        $where = '';
        if (!empty($where_clauses)) {
            $where = 'WHERE ' . implode(' AND ', $where_clauses);
        }
        
        // شمارش کل رکوردها
        $count_query = "SELECT COUNT(*) FROM {$wpdb->prefix}var_transactions t
                        LEFT JOIN {$wpdb->users} u ON t.user_id = u.ID
                        $where";
        
        if (!empty($where_params)) {
            $count_query = $wpdb->prepare($count_query, $where_params);
        }
        
        $total_transactions = $wpdb->get_var($count_query);
        $total_pages = ceil($total_transactions / $per_page);
        
        // دریافت لیست تراکنش‌ها
        $query = "SELECT t.*, u.user_login, u.display_name, u.user_email 
                  FROM {$wpdb->prefix}var_transactions t
                  LEFT JOIN {$wpdb->users} u ON t.user_id = u.ID
                  $where
                  ORDER BY t.created_at DESC
                  LIMIT %d, %d";
        
        $where_params[] = $offset;
        $where_params[] = $per_page;
        
        $query = $wpdb->prepare($query, $where_params);
        $transactions = $wpdb->get_results($query);
        
        // آمار
        $stats = array(
            'total' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_transactions"),
            'pending' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_transactions WHERE status = 'pending'"),
            'completed' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_transactions WHERE status = 'completed'"),
            'failed' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_transactions WHERE status = 'failed'"),
        );
        
        ?>
        <div class="wrap">
            <h1><?php _e('مدیریت تراکنش‌ها', 'video-ads-rewards'); ?></h1>
            
            <?php if ($user_id > 0): ?>
                <?php 
                $user = get_user_by('id', $user_id);
                if ($user): ?>
                    <div class="notice notice-info">
                        <p><?php echo sprintf(__('در حال نمایش تراکنش‌های کاربر: %s (ID: %d)', 'video-ads-rewards'), 
                            esc_html($user->display_name ?: $user->user_login), $user_id); ?></p>
                        <p><a href="<?php echo admin_url('admin.php?page=var-transactions'); ?>"><?php _e('مشاهده همه تراکنش‌ها', 'video-ads-rewards'); ?></a></p>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
            
            <div class="var-stats-cards">
                <div class="var-stat-card">
                    <h3><?php echo number_format($stats['total']); ?></h3>
                    <p><?php _e('کل تراکنش‌ها', 'video-ads-rewards'); ?></p>
                </div>
                
                <div class="var-stat-card">
                    <h3><?php echo number_format($stats['pending']); ?></h3>
                    <p><?php _e('در انتظار تأیید', 'video-ads-rewards'); ?></p>
                </div>
                
                <div class="var-stat-card">
                    <h3><?php echo number_format($stats['completed']); ?></h3>
                    <p><?php _e('تکمیل شده', 'video-ads-rewards'); ?></p>
                </div>
                
                <div class="var-stat-card">
                    <h3><?php echo number_format($stats['failed']); ?></h3>
                    <p><?php _e('ناموفق', 'video-ads-rewards'); ?></p>
                </div>
            </div>
            
            <div class="var-admin-section">
                <div class="var-filters">
                    <form method="get" action="<?php echo admin_url('admin.php'); ?>">
                        <input type="hidden" name="page" value="var-transactions">
                        
                        <div class="var-filter-row">
                            <div class="var-filter-group">
                                <label><?php _e('نوع تراکنش:', 'video-ads-rewards'); ?></label>
                                <select name="type">
                                    <option value=""><?php _e('همه انواع', 'video-ads-rewards'); ?></option>
                                    <option value="credit" <?php selected($type_filter == 'credit'); ?>>
                                        <?php _e('واریز (پاداش)', 'video-ads-rewards'); ?>
                                    </option>
                                    <option value="debit" <?php selected($type_filter == 'debit'); ?>>
                                        <?php _e('برداشت', 'video-ads-rewards'); ?>
                                    </option>
                                    <option value="deposit" <?php selected($type_filter == 'deposit'); ?>>
                                        <?php _e('سپرده (واریز توسط کاربر)', 'video-ads-rewards'); ?>
                                    </option>
                                </select>
                            </div>
                            
                            <div class="var-filter-group">
                                <label><?php _e('وضعیت:', 'video-ads-rewards'); ?></label>
                                <select name="status">
                                    <option value=""><?php _e('همه وضعیت‌ها', 'video-ads-rewards'); ?></option>
                                    <option value="completed" <?php selected($status_filter == 'completed'); ?>>
                                        <?php _e('تکمیل شده', 'video-ads-rewards'); ?>
                                    </option>
                                    <option value="pending" <?php selected($status_filter == 'pending'); ?>>
                                        <?php _e('در انتظار', 'video-ads-rewards'); ?>
                                    </option>
                                    <option value="failed" <?php selected($status_filter == 'failed'); ?>>
                                        <?php _e('ناموفق', 'video-ads-rewards'); ?>
                                    </option>
                                </select>
                            </div>
                            
                            <div class="var-filter-group">
                                <label><?php _e('جستجو:', 'video-ads-rewards'); ?></label>
                                <input type="text" name="search" placeholder="<?php _e('نام کاربر، ایمیل یا توضیحات...', 'video-ads-rewards'); ?>" 
                                       value="<?php echo esc_attr($search); ?>">
                            </div>
                            
                            <div class="var-filter-group">
                                <button type="submit" class="button button-primary"><?php _e('اعمال فیلتر', 'video-ads-rewards'); ?></button>
                                <a href="<?php echo admin_url('admin.php?page=var-transactions'); ?>" class="button">
                                    <?php _e('حذف فیلترها', 'video-ads-rewards'); ?>
                                </a>
                            </div>
                        </div>
                    </form>
                </div>
                
                <div class="var-admin-card">
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th><?php _e('ID', 'video-ads-rewards'); ?></th>
                                <th><?php _e('کاربر', 'video-ads-rewards'); ?></th>
                                <th><?php _e('نوع', 'video-ads-rewards'); ?></th>
                                <th><?php _e('مبلغ', 'video-ads-rewards'); ?></th>
                                <th><?php _e('توضیحات', 'video-ads-rewards'); ?></th>
                                <th><?php _e('وضعیت', 'video-ads-rewards'); ?></th>
                                <th><?php _e('تاریخ', 'video-ads-rewards'); ?></th>
                                <th><?php _e('عملیات', 'video-ads-rewards'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($transactions): ?>
                                <?php foreach ($transactions as $transaction): ?>
                                    <tr>
                                        <td><?php echo $transaction->id; ?></td>
                                        <td>
                                            <?php if ($transaction->user_id): ?>
                                                <strong><?php echo esc_html($transaction->display_name ?: $transaction->user_login); ?></strong>
                                                <br><small><?php echo esc_html($transaction->user_email); ?></small>
                                                <br><small>ID: <?php echo $transaction->user_id; ?></small>
                                            <?php else: ?>
                                                <em><?php _e('کاربر حذف شده', 'video-ads-rewards'); ?></em>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="var-transaction-type var-type-<?php echo $transaction->type; ?>">
                                                <?php echo $transaction->type == 'credit' ? __('واریز (پاداش)', 'video-ads-rewards') : 
                                                       ($transaction->type == 'debit' ? __('برداشت', 'video-ads-rewards') : __('سپرده', 'video-ads-rewards')); ?>
                                            </span>
                                        </td>
                                        <td class="<?php echo $transaction->type == 'credit' || $transaction->type == 'deposit' ? 'var-amount-positive' : 'var-amount-negative'; ?>">
                                            <?php echo $transaction->type == 'credit' || $transaction->type == 'deposit' ? '+' : '-'; ?>
                                            <?php echo number_format($transaction->amount); ?> <?php _e('تومان', 'video-ads-rewards'); ?>
                                        </td>
                                        <td><?php echo esc_html($transaction->description); ?></td>
                                        <td>
                                            <span class="var-transaction-status var-status-<?php echo $transaction->status; ?>">
                                                <?php echo $transaction->status == 'completed' ? __('تکمیل شده', 'video-ads-rewards') : 
                                                       ($transaction->status == 'pending' ? __('در انتظار', 'video-ads-rewards') : __('ناموفق', 'video-ads-rewards')); ?>
                                            </span>
                                        </td>
                                        <td><?php echo date_i18n('Y/m/d H:i', strtotime($transaction->created_at)); ?></td>
                                        <td>
                                            <?php if ($transaction->status == 'pending'): ?>
                                                <?php if ($transaction->type == 'debit'): ?>
                                                    <button class="button button-small var-approve-withdrawal" 
                                                            data-transaction-id="<?php echo $transaction->id; ?>"
                                                            data-user-id="<?php echo $transaction->user_id; ?>">
                                                        <?php _e('تایید برداشت', 'video-ads-rewards'); ?>
                                                    </button>
                                                <?php elseif ($transaction->type == 'deposit'): ?>
                                                    <button class="button button-small var-approve-deposit" 
                                                            data-transaction-id="<?php echo $transaction->id; ?>"
                                                            data-user-id="<?php echo $transaction->user_id; ?>"
                                                            data-amount="<?php echo $transaction->amount; ?>">
                                                        <?php _e('تایید واریز', 'video-ads-rewards'); ?>
                                                    </button>
                                                    <button class="button button-small button-danger var-reject-deposit" 
                                                            data-transaction-id="<?php echo $transaction->id; ?>"
                                                            data-user-id="<?php echo $transaction->user_id; ?>">
                                                        <?php _e('رد واریز', 'video-ads-rewards'); ?>
                                                    </button>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="8" class="var-no-data">
                                        <?php _e('هیچ تراکنشی یافت نشد.', 'video-ads-rewards'); ?>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                    
                    <?php if ($total_pages > 1): ?>
                        <div class="var-pagination">
                            <?php
                            echo paginate_links(array(
                                'base' => add_query_arg('paged', '%#%'),
                                'format' => '',
                                'prev_text' => __('&laquo; قبلی', 'video-ads-rewards'),
                                'next_text' => __('بعدی &raquo;', 'video-ads-rewards'),
                                'total' => $total_pages,
                                'current' => $current_page
                            ));
                            ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        
        <style>
        .var-stats-cards {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin: 30px 0;
        }
        
        .var-stat-card {
            background: white;
            border-radius: 8px;
            padding: 20px;
            text-align: center;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .var-stat-card h3 {
            font-size: 28px;
            color: #0073aa;
            margin: 0 0 10px 0;
        }
        
        .var-stat-card p {
            color: #666;
            margin: 0;
        }
        
        .var-filter-row {
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            align-items: flex-end;
        }
        
        .var-filter-group {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }
        
        .var-filter-group label {
            font-weight: 600;
            font-size: 13px;
        }
        
        .var-filter-group select,
        .var-filter-group input {
            min-width: 180px;
            padding: 6px 10px;
        }
        
        .var-filters {
            background: white;
            padding: 20px;
            margin: 20px 0;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .var-transaction-type {
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: bold;
        }
        
        .var-type-credit {
            background: #d4edda;
            color: #155724;
        }
        
        .var-type-debit {
            background: #f8d7da;
            color: #721c24;
        }
        
        .var-type-deposit {
            background: #cce5ff;
            color: #004085;
        }
        
        .var-amount-positive {
            color: #28a745;
            font-weight: bold;
        }
        
        .var-amount-negative {
            color: #dc3545;
            font-weight: bold;
        }
        
        .var-transaction-status {
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: bold;
        }
        
        .var-status-completed {
            background: #d4edda;
            color: #155724;
        }
        
        .var-status-pending {
            background: #fff3cd;
            color: #856404;
        }
        
        .var-status-failed {
            background: #f8d7da;
            color: #721c24;
        }
        
        .button-danger {
            background: #dc3545;
            color: white;
            border-color: #dc3545;
        }
        
        .button-danger:hover {
            background: #c82333;
            border-color: #bd2130;
        }
        </style>
        
        <script>
        jQuery(document).ready(function($) {
            // تأیید درخواست برداشت
            $('.var-approve-withdrawal').on('click', function() {
                var button = $(this);
                var transactionId = button.data('transaction-id');
                var userId = button.data('user-id');
                
                if (!confirm(var_admin_ajax.strings.confirm_approve)) {
                    return;
                }
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'var_approve_withdrawal',
                        transaction_id: transactionId,
                        user_id: userId,
                        nonce: var_admin_ajax.nonce
                    },
                    beforeSend: function() {
                        button.prop('disabled', true).text(var_admin_ajax.strings.processing);
                    },
                    success: function(response) {
                        if (response.success) {
                            alert('درخواست برداشت با موفقیت تایید شد.');
                            location.reload();
                        } else {
                            alert(response.data.message || 'خطا در تایید درخواست');
                            button.prop('disabled', false).text('تایید برداشت');
                        }
                    },
                    error: function() {
                        alert(var_admin_ajax.strings.error);
                        button.prop('disabled', false).text('تایید برداشت');
                    }
                });
            });
            
            // تأیید درخواست واریز
            $('.var-approve-deposit').on('click', function() {
                var button = $(this);
                var transactionId = button.data('transaction-id');
                var userId = button.data('user-id');
                var amount = button.data('amount');
                
                if (!confirm(var_admin_ajax.strings.confirm_approve + '\nمبلغ: ' + amount.toLocaleString() + ' تومان')) {
                    return;
                }
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'var_approve_deposit',
                        transaction_id: transactionId,
                        user_id: userId,
                        nonce: var_admin_ajax.nonce
                    },
                    beforeSend: function() {
                        button.prop('disabled', true).text(var_admin_ajax.strings.processing);
                    },
                    success: function(response) {
                        if (response.success) {
                            alert('درخواست واریز با موفقیت تایید شد و مبلغ به کیف پول کاربر اضافه گردید.');
                            location.reload();
                        } else {
                            alert(response.data.message || 'خطا در تایید درخواست');
                            button.prop('disabled', false).text('تایید واریز');
                        }
                    },
                    error: function() {
                        alert(var_admin_ajax.strings.error);
                        button.prop('disabled', false).text('تایید واریز');
                    }
                });
            });
            
            // رد درخواست واریز
            $('.var-reject-deposit').on('click', function() {
                var button = $(this);
                var transactionId = button.data('transaction-id');
                var userId = button.data('user-id');
                
                var reason = prompt('لطفاً دلیل رد درخواست را وارد کنید:', '');
                if (reason === null) {
                    return;
                }
                
                if (!reason.trim()) {
                    alert('لطفاً دلیل رد درخواست را وارد کنید.');
                    return;
                }
                
                if (!confirm(var_admin_ajax.strings.confirm_reject + '\nدلیل: ' + reason)) {
                    return;
                }
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'var_reject_deposit',
                        transaction_id: transactionId,
                        user_id: userId,
                        reason: reason,
                        nonce: var_admin_ajax.nonce
                    },
                    beforeSend: function() {
                        button.prop('disabled', true).text(var_admin_ajax.strings.processing);
                    },
                    success: function(response) {
                        if (response.success) {
                            alert('درخواست واریز با موفقیت رد شد.');
                            location.reload();
                        } else {
                            alert(response.data.message || 'خطا در رد درخواست');
                            button.prop('disabled', false).text('رد واریز');
                        }
                    },
                    error: function() {
                        alert(var_admin_ajax.strings.error);
                        button.prop('disabled', false).text('رد واریز');
                    }
                });
            });
        });
        </script>
        <?php
    }
    public function admin_stats() {
        global $wpdb;
        
        // آمار کلی
        $total_views = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views");
        $total_completed_views = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views WHERE is_completed = 1");
        $total_rewards = $wpdb->get_var("SELECT SUM(reward_earned) FROM {$wpdb->prefix}var_video_views");
        
        // آمار 30 روز گذشته
        $thirty_days_ago = date('Y-m-d', strtotime('-30 days'));
        $views_by_day = $wpdb->get_results(
            "SELECT DATE(created_at) as date, COUNT(*) as views, SUM(reward_earned) as rewards
             FROM {$wpdb->prefix}var_video_views 
             WHERE created_at >= '$thirty_days_ago'
             GROUP BY DATE(created_at)
             ORDER BY date DESC"
        );
        
        // ویدیوهای پربازدید
        $popular_videos = $wpdb->get_results(
            "SELECT v.id, v.title, COUNT(vv.id) as views, SUM(vv.reward_earned) as total_rewards
             FROM {$wpdb->prefix}var_videos v
             LEFT JOIN {$wpdb->prefix}var_video_views vv ON v.id = vv.video_id
             GROUP BY v.id
             ORDER BY views DESC
             LIMIT 10"
        );
        
        ?>
        <div class="wrap">
            <h1><?php _e('آمار بازدیدها', 'video-ads-rewards'); ?></h1>
            
            <div class="var-stats-overview">
                <div class="var-stat-card">
                    <h3><?php echo number_format($total_views); ?></h3>
                    <p><?php _e('کل بازدیدها', 'video-ads-rewards'); ?></p>
                </div>
                
                <div class="var-stat-card">
                    <h3><?php echo number_format($total_completed_views); ?></h3>
                    <p><?php _e('بازدیدهای کامل', 'video-ads-rewards'); ?></p>
                </div>
                
                <div class="var-stat-card">
                    <h3><?php echo number_format($total_rewards); ?></h3>
                    <p><?php _e('کل پاداش‌ها', 'video-ads-rewards'); ?></p>
                </div>
            </div>
            
            <div class="var-stats-charts">
                <div class="var-chart-card">
                    <h3><?php _e('آمار 30 روز گذشته', 'video-ads-rewards'); ?></h3>
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th><?php _e('تاریخ', 'video-ads-rewards'); ?></th>
                                <th><?php _e('تعداد بازدید', 'video-ads-rewards'); ?></th>
                                <th><?php _e('مبلغ پاداش', 'video-ads-rewards'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($views_by_day as $day): ?>
                                <tr>
                                    <td><?php echo date_i18n('Y/m-d', strtotime($day->date)); ?></td>
                                    <td><?php echo number_format($day->views); ?></td>
                                    <td><?php echo number_format($day->rewards); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                
                <div class="var-chart-card">
                    <h3><?php _e('ویدیوهای پربازدید', 'video-ads-rewards'); ?></h3>
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th><?php _e('ویدیو', 'video-ads-rewards'); ?></th>
                                <th><?php _e('بازدید', 'video-ads-rewards'); ?></th>
                                <th><?php _e('کل پاداش', 'video-ads-rewards'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($popular_videos as $video): ?>
                                <tr>
                                    <td><?php echo esc_html($video->title); ?></td>
                                    <td><?php echo number_format($video->views); ?></td>
                                    <td><?php echo number_format($video->total_rewards); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        
        <style>
        .var-stats-overview {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin: 30px 0;
        }
        
        .var-stats-charts {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(400px, 1fr));
            gap: 30px;
        }
        
        .var-stat-card,
        .var-chart-card {
            background: white;
            border-radius: 8px;
            padding: 25px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .var-stat-card h3 {
            font-size: 32px;
            color: #0073aa;
            margin: 0 0 10px 0;
        }
        
        .var-stat-card p {
            color: #666;
            margin: 0;
            font-size: 16px;
        }
        </style>
        <?php
    }
    public function admin_settings() {
        if (isset($_POST['submit'])) {
            if (wp_verify_nonce($_POST['var_settings_nonce'], 'var_settings_action')) {
                // ذخیره تنظیمات
                update_option('var_completion_percentage', intval($_POST['completion_percentage']));
                update_option('var_minimum_withdrawal', intval($_POST['minimum_withdrawal']));
                update_option('var_minimum_deposit', intval($_POST['minimum_deposit']));
                update_option('var_admin_email', sanitize_email($_POST['admin_email']));
                update_option('var_payment_methods', sanitize_textarea_field($_POST['payment_methods']));
                update_option('var_deposit_notification', isset($_POST['deposit_notification']) ? 1 : 0);
                
                echo '<div class="notice notice-success"><p>' . __('تنظیمات با موفقیت ذخیره شد.', 'video-ads-rewards') . '</p></div>';
            }
        }
        
        // دریافت تنظیمات فعلی
        $completion_percentage = get_option('var_completion_percentage', 90);
        $minimum_withdrawal = get_option('var_minimum_withdrawal', 10000);
        $minimum_deposit = get_option('var_minimum_deposit', 10000);
        $admin_email = get_option('var_admin_email', get_option('admin_email'));
        $payment_methods = get_option('var_payment_methods', "حساب بانکی\nکارت به کارت\nدرگاه آنلاین");
        $deposit_notification = get_option('var_deposit_notification', 1);
        
        ?>
        <div class="wrap">
            <h1><?php _e('تنظیمات سیستم', 'video-ads-rewards'); ?></h1>
            
            <div class="var-settings-form">
                <form method="post" action="">
                    <?php wp_nonce_field('var_settings_action', 'var_settings_nonce'); ?>
                    
                    <div class="var-settings-section">
                        <h3><?php _e('تنظیمات عمومی', 'video-ads-rewards'); ?></h3>
                        
                        <div class="var-form-group">
                            <label for="completion_percentage"><?php _e('درصد تکمیل ویدیو برای دریافت پاداش', 'video-ads-rewards'); ?></label>
                            <input type="number" id="completion_percentage" name="completion_percentage" 
                                   min="1" max="100" value="<?php echo $completion_percentage; ?>" required>
                            <small><?php _e('کاربر باید حداقل چند درصد ویدیو را تماشا کند تا پاداش دریافت کند', 'video-ads-rewards'); ?></small>
                        </div>
                        
                        <div class="var-form-group">
                            <label for="minimum_withdrawal"><?php _e('حداقل مبلغ برداشت (تومان)', 'video-ads-rewards'); ?></label>
                            <input type="number" id="minimum_withdrawal" name="minimum_withdrawal" 
                                   min="1000" step="1000" value="<?php echo $minimum_withdrawal; ?>" required>
                            <small><?php _e('حداقل مبلغی که کاربر می‌تواند برداشت کند', 'video-ads-rewards'); ?></small>
                        </div>
                        
                        <div class="var-form-group">
                            <label for="minimum_deposit"><?php _e('حداقل مبلغ واریز (تومان)', 'video-ads-rewards'); ?></label>
                            <input type="number" id="minimum_deposit" name="minimum_deposit" 
                                   min="1000" step="1000" value="<?php echo $minimum_deposit; ?>" required>
                            <small><?php _e('حداقل مبلغی که کاربر می‌تواند درخواست واریز دهد', 'video-ads-rewards'); ?></small>
                        </div>
                    </div>
                    
                    <div class="var-settings-section">
                        <h3><?php _e('تنظیمات پرداخت', 'video-ads-rewards'); ?></h3>
                        
                        <div class="var-form-group">
                            <label for="admin_email"><?php _e('ایمیل مدیر', 'video-ads-rewards'); ?></label>
                            <input type="email" id="admin_email" name="admin_email" 
                                   value="<?php echo esc_attr($admin_email); ?>" required class="regular-text">
                            <small><?php _e('ایمیل دریافت نوتیفیکیشن‌های سیستم', 'video-ads-rewards'); ?></small>
                        </div>
                        
                        <div class="var-form-group">
                            <label for="payment_methods"><?php _e('روش‌های پرداخت', 'video-ads-rewards'); ?></label>
                            <textarea id="payment_methods" name="payment_methods" rows="5" class="large-text"><?php echo esc_textarea($payment_methods); ?></textarea>
                            <small><?php _e('هر روش پرداخت در یک خط جدید (برای نمایش در فرم‌ها)', 'video-ads-rewards'); ?></small>
                        </div>
                        
                        <div class="var-form-group">
                            <label>
                                <input type="checkbox" id="deposit_notification" name="deposit_notification" value="1" <?php checked($deposit_notification, 1); ?>>
                                <?php _e('ارسال ایمیل به مدیر هنگام ثبت درخواست واریز جدید', 'video-ads-rewards'); ?>
                            </label>
                        </div>
                    </div>
                    
                    <div class="var-settings-actions">
                        <button type="submit" name="submit" class="button button-primary">
                            <?php _e('ذخیره تنظیمات', 'video-ads-rewards'); ?>
                        </button>
                    </div>
                </form>
            </div>
            
            <div class="var-system-info">
                <h3><?php _e('اطلاعات سیستم', 'video-ads-rewards'); ?></h3>
                <table class="widefat">
                    <tr>
                        <th><?php _e('ورژن پلاگین', 'video-ads-rewards'); ?></th>
                        <td><?php echo VAR_VERSION; ?></td>
                    </tr>
                    <tr>
                        <th><?php _e('ورژن دیتابیس', 'video-ads-rewards'); ?></th>
                        <td><?php echo get_option('var_db_version', '1.0.0'); ?></td>
                    </tr>
                    <tr>
                        <th><?php _e('تعداد ویدیوها', 'video-ads-rewards'); ?></th>
                        <td>
                            <?php 
                            global $wpdb;
                            echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_videos"); 
                            ?>
                        </td>
                    </tr>
                    <tr>
                        <th><?php _e('تعداد کاربران', 'video-ads-rewards'); ?></th>
                        <td>
                            <?php 
                            global $wpdb;
                            echo $wpdb->get_var("SELECT COUNT(DISTINCT user_id) FROM {$wpdb->prefix}var_wallets"); 
                            ?>
                        </td>
                    </tr>
                    <tr>
                        <th><?php _e('درخواست‌های در انتظار', 'video-ads-rewards'); ?></th>
                        <td>
                            <?php 
                            global $wpdb;
                            echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_transactions WHERE status = 'pending'"); 
                            ?>
                        </td>
                    </tr>
                </table>
            </div>
        </div>
        
        <style>
        .var-settings-form {
            background: white;
            border-radius: 8px;
            padding: 30px;
            margin: 20px 0;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .var-settings-section {
            margin-bottom: 40px;
            padding-bottom: 30px;
            border-bottom: 1px solid #eaeaea;
        }
        
        .var-settings-section h3 {
            margin-top: 0;
            color: #333;
            padding-bottom: 10px;
            border-bottom: 2px solid #f0f0f0;
        }
        
        .var-form-group {
            margin-bottom: 20px;
        }
        
        .var-form-group label {
            display: block;
            margin-bottom: 8px;
            font-weight: 600;
            color: #333;
        }
        
        .var-form-group input,
        .var-form-group textarea {
            width: 100%;
            max-width: 400px;
            padding: 8px 12px;
            border: 1px solid #ddd;
            border-radius: 4px;
        }
        
        .var-form-group textarea {
            resize: vertical;
            min-height: 80px;
        }
        
        .var-form-group small {
            display: block;
            margin-top: 5px;
            color: #666;
            font-size: 13px;
        }
        
        .var-settings-actions {
            margin-top: 30px;
            padding-top: 20px;
            border-top: 1px solid #eaeaea;
        }
        
        .var-system-info {
            background: white;
            border-radius: 8px;
            padding: 30px;
            margin: 20px 0;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .var-system-info table {
            border-collapse: collapse;
            width: 100%;
        }
        
        .var-system-info th,
        .var-system-info td {
            padding: 10px 15px;
            border-bottom: 1px solid #eaeaea;
            text-align: right;
        }
        
        .var-system-info th {
            background: #f8f9fa;
            width: 200px;
        }
        </style>
        <?php
    }
  private function handle_video_upload($video_id, $file) {
        $allowed_types = array('video/mp4', 'video/mpeg', 'video/webm', 'video/ogg');
        
        if (!in_array($file['type'], $allowed_types)) {
            return false;
        }
        
        if ($file['size'] > VAR_MAX_FILE_SIZE) {
            return false;
        }
        
        $file_ext = pathinfo($file['name'], PATHINFO_EXTENSION);
        $file_name = 'video_' . $video_id . '_' . time() . '.' . $file_ext;
        $file_path = $this->upload_dir . $file_name;
        
        if (move_uploaded_file($file['tmp_name'], $file_path)) {
            global $wpdb;
            $wpdb->update(
                "{$wpdb->prefix}var_videos",
                array('video_file' => $file_name),
                array('id' => $video_id)
            );
            return true;
        }
        
        return false;
    }
    
    private function handle_thumbnail_upload($video_id, $file) {
        $allowed_types = array('image/jpeg', 'image/png', 'image/gif', 'image/webp');
        
        if (!in_array($file['type'], $allowed_types)) {
            return false;
        }
        
        $file_ext = pathinfo($file['name'], PATHINFO_EXTENSION);
        $file_name = 'thumb_' . $video_id . '_' . time() . '.' . $file_ext;
        $file_path = $this->upload_dir . $file_name;
        
        if (move_uploaded_file($file['tmp_name'], $file_path)) {
            global $wpdb;
            $wpdb->update(
                "{$wpdb->prefix}var_videos",
                array('thumbnail' => $file_name),
                array('id' => $video_id)
            );
            return true;
        }
        
        return false;
    }
    

   public function add_videojs_footer() {
        global $post;
        if (is_a($post, 'WP_Post') && (has_shortcode($post->post_content, 'video_ad') || 
            has_shortcode($post->post_content, 'video_list'))) {
            ?>
            <script>
            if (typeof videojs !== 'undefined') {
                videojs.addLanguage('fa', {
                    "Play": "پخش",
                    "Pause": "توقف",
                    "Current Time": "زمان فعلی",
                    "Duration": "مدت زمان",
                    "Remaining Time": "زمان باقی‌مانده",
                    "Stream Type": "نوع استریم",
                    "LIVE": "زنده",
                    "Loaded": "بارگیری شده",
                    "Progress": "پیشرفت",
                    "Fullscreen": "تمام صفحه",
                    "Non-Fullscreen": "خروج از تمام صفحه",
                    "Mute": "بی‌صدا",
                    "Unmute": "صدادار",
                    "Playback Rate": "سرعت پخش",
                    "Subtitles": "زیرنویس",
                    "subtitles off": "بدون زیرنویس",
                    "Captions": "توضیحات",
                    "captions off": "بدون توضیحات",
                    "Chapters": "فصل‌ها",
                    "You aborted the media playback": "شما پخش را متوقف کردید.",
                    "A network error caused the media download to fail part-way.": "خطای شبکه باعث توقف دانلود شد.",
                    "The media could not be loaded, either because the server or network failed or because the format is not supported.": "رسانه قابل بارگیری نیست. مشکل از سرور، شبکه یا فرمت نامعتبر است.",
                    "The media playback was aborted due to a corruption problem or because the media used features your browser did not support.": "پخش متوقف شد. مشکل از فایل خراب یا ویژگی‌های پشتیبانی‌نشده است.",
                    "No compatible source was found for this media.": "هیچ منبع سازگاری برای این رسانه یافت نشد.",
                    "Play Video": "پخش ویدیو",
                    "Close": "بستن",
                    "Modal Window": "پنجره مودال",
                    "This is a modal window": "این یک پنجره مودال است",
                    "This modal can be closed by pressing the Escape key or activating the close button.": "این پنجره با کلید Escape یا دکمه بستن، بسته می‌شود.",
                    ", opens captions settings dialog": "، باز کردن تنظیمات توضیحات",
                    ", opens subtitles settings dialog": "، باز کردن تنظیمات زیرنویس",
                    ", selected": "، انتخاب شده",
                    "Skip backward {1} seconds": "عقب برو {1} ثانیه",
                    "Skip forward {1} seconds": "جلو برو {1} ثانیه"
                });
            }
            </script>
            <?php
        }
    }
        public function shortcode_video_ad($atts) {
        if (!is_user_logged_in()) {
            return $this->render_login_message();
        }
        
        $atts = shortcode_atts(array(
            'id' => 0, 
            'width' => '100%', 
            'height' => '500',
            'autoplay' => 'false'
        ), $atts);
        
        $user_id = get_current_user_id();
        global $wpdb;
        
        // اگر ID مشخص شده، آن ویدیو را نمایش بده
        if ($atts['id'] > 0) {
            $video = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}var_videos WHERE id = %d AND status = 'active'",
                intval($atts['id'])
            ));
            
            if ($video) {
                // بررسی دسترسی به ویدیو
                $is_available = $this->is_video_available_for_user($video->id, $user_id);
                if (!$is_available) {
                    return '<div class="var-limit-reached">' . 
                           __('شما در 24 ساعت گذشته این ویدیو را تماشا کرده‌اید. لطفاً 24 ساعت صبر کنید.', 'video-ads-rewards') . 
                           '<br><a href="' . get_permalink(get_option('var_list_page_id')) . '" class="var-btn">' . __('مشاهده ویدیوهای دیگر', 'video-ads-rewards') . '</a>' .
                           '</div>';
                }
            }
        } else {
            // ویدیوی تصادفی که کاربر می‌تواند ببیند
            $video = $this->get_next_available_video_for_user($user_id);
        }
        
        if (!$video) {
            return '<div class="var-no-videos">' . 
                   __('هیچ ویدیوی فعالی برای شما موجود نیست. ممکن است همه ویدیوها را در 24 ساعت گذشته دیده باشید یا ویدیو در حال حاضر غیرفعال باشد.', 'video-ads-rewards') . 
                   '<br><a href="' . get_permalink(get_option('var_list_page_id')) . '" class="var-btn">' . __('مشاهده لیست ویدیوها', 'video-ads-rewards') . '</a>' .
                   '</div>';
        }
        
        // ذخیره در session
        $_SESSION['var_current_video_id'] = $video->id;
        
        $video_url = $video->video_file ? $this->upload_url . $video->video_file : '';
        $thumbnail_url = $video->thumbnail ? $this->upload_url . $video->thumbnail : '';
        
        ob_start();
        ?>
        <div class="var-video-container" data-video-id="<?php echo esc_attr($video->id); ?>">
            <div class="var-video-header">
                <h3><?php echo esc_html($video->title); ?></h3>
                <div class="var-reward">
                    <?php echo __('پاداش:', 'video-ads-rewards') . ' ' . number_format($video->reward) . ' ' . __('تومان', 'video-ads-rewards'); ?>
                </div>
            </div>
            
            <div class="var-video-info">
                <div class="var-video-meta">
                    <span class="var-meta-item">
                        <i class="var-icon var-icon-time">⏱️</i>
                        <?php echo gmdate("i:s", $video->duration ?: 60); ?>
                    </span>
                    <span class="var-meta-item">
                        <i class="var-icon var-icon-eye">👁️</i>
                        <?php echo number_format($video->views_count); ?> <?php _e('بازدید', 'video-ads-rewards'); ?>
                    </span>
                    <span class="var-meta-item">
                        <i class="var-icon var-icon-limit">🔒</i>
                        1 <?php _e('بار در 24 ساعت', 'video-ads-rewards'); ?>
                    </span>
                </div>
                
                <div class="var-availability-info">
                    <div class="var-availability-status var-status-available">
                        <?php _e('✅ این ویدیو برای شما قابل مشاهده است', 'video-ads-rewards'); ?>
                    </div>
                    <p class="var-availability-note">
                        <?php _e('شما می‌توانید این ویدیو را یک بار در 24 ساعت تماشا کنید. پس از تماشای کامل، پاداش به کیف پول شما اضافه می‌شود.', 'video-ads-rewards'); ?>
                    </p>
                </div>
            </div>
            
            <div class="var-video-player-container">
                <div class="var-video-player-wrapper">
                    <?php if ($video_url): ?>
                        <video id="var-video-<?php echo $video->id; ?>" 
                               class="video-js vjs-default-skin vjs-big-play-centered var-restricted-video" 
                               controls preload="auto" 
                               width="<?php echo esc_attr($atts['width']); ?>" 
                               height="<?php echo esc_attr($atts['height']); ?>"
                               data-setup='{"fluid": true, "responsive": true, "playbackRates": false, "userActions": {"click": false, "doubleClick": false, "hotkeys": false}}'
                               <?php echo $thumbnail_url ? 'poster="' . esc_url($thumbnail_url) . '"' : ''; ?>
                               <?php echo $atts['autoplay'] === 'true' ? 'autoplay' : ''; ?>>
                            <source src="<?php echo esc_url($video_url); ?>" type="video/mp4">
                            <p class="vjs-no-js">
                                <?php _e('برای مشاهده این ویدیو لطفا جاوااسکریپت را فعال کنید', 'video-ads-rewards'); ?>
                            </p>
                        </video>
                    <?php else: ?>
                        <div class="var-no-video-file">
                            <p><?php _e('فایل ویدیو آپلود نشده است. لطفا با مدیر سایت تماس بگیرید.', 'video-ads-rewards'); ?></p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <?php if ($video_url): ?>
            <!-- بخش نمایش درصد پیشرفت -->
            <div class="var-progress-wrapper">
                <div class="var-progress-info">
                    <div class="var-progress-text">
                        <span class="var-current-time">00:00</span> / <span class="var-duration"><?php echo gmdate("i:s", $video->duration); ?></span>
                    </div>
                    <div class="var-progress-percent">0%</div>
                </div>
                <div class="var-progress-bar">
                    <div class="var-progress-fill" style="width: 0%"></div>
                </div>
            </div>  
            <div class="var-instructions">
                <p><strong><?php _e('نکات مهم:', 'video-ads-rewards'); ?></strong></p>
                <ul>
                    <li><?php printf(__('برای دریافت پاداش باید حداقل %d%% ویدیو را تماشا کنید', 'video-ads-rewards'), get_option('var_completion_percentage', 90)); ?></li>
                    <li><?php echo __('هر ویدیو را می‌توانید هر 24 ساعت فقط 1 بار تماشا کنید', 'video-ads-rewards'); ?></li>
                    <li><?php _e('پس از اتمام ویدیو، دکمه "دریافت پاداش" فعال می‌شود', 'video-ads-rewards'); ?></li>
                    <li><?php _e('در صورت خروج از صفحه، پاداش دریافت نخواهید کرد', 'video-ads-rewards'); ?></li>
                    <li><?php _e('امکان جلو یا عقب بردن ویدیو وجود ندارد', 'video-ads-rewards'); ?></li>
                </ul>
            </div>
            
            <div class="var-actions">
                <button class="var-btn var-start-btn" data-video-id="<?php echo $video->id; ?>">
                    <?php _e('شروع تماشا', 'video-ads-rewards'); ?>
                </button>
                <button class="var-btn var-complete-btn" data-video-id="<?php echo $video->id; ?>" disabled>
                    <?php _e('دریافت پاداش', 'video-ads-rewards'); ?>
                </button>
                <a href="<?php echo get_permalink(get_option('var_list_page_id')); ?>" class="var-btn var-other-videos-btn">
                    <?php _e('ویدیوهای دیگر', 'video-ads-rewards'); ?>
                </a>
            </div>
            
            <div class="var-messages"></div>
            
            <script>
            jQuery(document).ready(function($) {
                var videoId = <?php echo $video->id; ?>;
				 var videoDuration = <?php echo $video->duration ?: 60; ?>;
                var playerId = 'var-video-' + videoId;
                var container = $('.var-video-container');
                
                function checkVideoJS() {
                    if (typeof videojs !== 'undefined') {
                        initVideoPlayer();
                    } else {
                        setTimeout(checkVideoJS, 100);
                    }
                }
                
                checkVideoJS();
                
                function initVideoPlayer() {
                    var player = videojs(playerId, {
                        responsive: true,
                        fluid: true,
                        language: 'fa',
                        playbackRates: false,
                        controlBar: {
                            volumePanel: {
                                inline: false
                            },
                            // فعال کردن نمایش زمان و پیشرفت
                            progressControl: true,
                            remainingTimeDisplay: true,
                            timeDivider: true,
                            durationDisplay: true,
                            currentTimeDisplay: true,
                            fullscreenToggle: true,
                            skipButtons: false
                        },
                        userActions: {
                            click: false,
                            doubleClick: false,
                            hotkeys: false
                        }
						function updateDuration() {
            var playerDuration = player.duration();
            if (playerDuration && !isNaN(playerDuration)) {
                duration = playerDuration; // از مدت زمان واقعی پلیر استفاده کن
                durationSpan.text(formatTime(duration));
            } else {
                // اگر پلیر duration نداشت، از مقدار دیتابیس استفاده کن
                duration = videoDuration;
                durationSpan.text(formatTime(duration));
            }
        }
        
        player.ready(function() {
            updateDuration();
        });
        
        player.on('loadedmetadata', function() {
            updateDuration();
        });
                    });
					
                    
                    // غیرفعال کردن امکان اسکراب روی نوار پیشرفت
                    player.controlBar.progressControl.disable();
                    
                    var startBtn = container.find('.var-start-btn');
                    var completeBtn = container.find('.var-complete-btn');
                    var progressFill = container.find('.var-progress-fill');
                    var currentTimeSpan = container.find('.var-current-time');
                    var durationSpan = container.find('.var-duration');
                    var progressPercentSpan = container.find('.var-progress-percent');
                    var messagesContainer = container.find('.var-messages');
                    
                    var isTracking = false;
                    var lastTrackedTime = 0;
                    var completionPercentage = <?php echo get_option('var_completion_percentage', 90); ?>;
                    var videoCompleted = false;
                    var lastValidTime = 0;
                    
                    // جلوگیری از تغییر زمان ویدیو با اسکراب
                    player.on('seeking', function(e) {
                        player.currentTime(lastValidTime);
                        showMessage('امکان تغییر زمان ویدیو وجود ندارد.', 'error');
                        return false;
                    });
                    
                    player.on('seeked', function(e) {
                        player.currentTime(lastValidTime);
                        showMessage('امکان تغییر زمان ویدیو وجود ندارد.', 'error');
                        return false;
                    });
                    
                    player.ready(function() {
                        var duration = player.duration();
                        if (duration && !isNaN(duration)) {
                            durationSpan.text(formatTime(duration));
                        }
                    });
                    
                    player.on('timeupdate', function() {
                        var currentTime = Math.floor(player.currentTime());
                        var duration = player.duration();
                        
                        // ذخیره آخرین زمان معتبر
                        if (currentTime >= lastValidTime) {
                            lastValidTime = currentTime;
                        } else {
                            // اگر کاربر سعی کرد عقب برگردد
                            player.currentTime(lastValidTime);
                            showMessage('امکان عقب بردن ویدیو وجود ندارد.', 'error');
                            return;
                        }
                        
                        if (duration && !isNaN(duration)) {
                            var progressPercent = (currentTime / duration) * 100;
                            
                            // به‌روزرسانی نوار پیشرفت و درصد
                            progressFill.css('width', progressPercent + '%');
                            currentTimeSpan.text(formatTime(currentTime));
                            progressPercentSpan.text(Math.floor(progressPercent) + '%');
                            
                            // فعال کردن دکمه دریافت پاداش در صورت رسیدن به درصد مورد نیاز
                            if (progressPercent >= completionPercentage && !videoCompleted) {
                                completeBtn.prop('disabled', false).addClass('active');
                            }
                            
                            // ردیابی زمان هر 3 ثانیه
                            if (isTracking && currentTime > lastTrackedTime + 2) {
                                trackVideoTime(videoId, currentTime);
                                lastTrackedTime = currentTime;
                            }
                        }
                    });
                    
                    player.on('play', function() {
                        if (!isTracking) {
                            startVideoTracking(videoId);
                            isTracking = true;
                            startBtn.prop('disabled', true).text('در حال تماشا...');
                        }
                    });
                    
                    player.on('ended', function() {
                        if (isTracking) {
                            var duration = Math.floor(player.duration());
                            trackVideoTime(videoId, duration);
                            completeBtn.prop('disabled', false).addClass('active').text('دریافت پاداش');
                            videoCompleted = true;
                            progressPercentSpan.text('100%');
                            progressFill.css('width', '100%');
                        }
                    });
                    
                    player.on('pause', function() {
                        if (isTracking) {
                            trackVideoTime(videoId, Math.floor(player.currentTime()));
                        }
                    });
                    
                    // جلوگیری از استفاده از کلیدهای کیبورد برای جلو/عقب
                    $(document).on('keydown', function(e) {
                        if ([37, 39, 38, 40].includes(e.keyCode)) {
                            if (player.hasFocus()) {
                                e.preventDefault();
                                e.stopPropagation();
                                showMessage('امکان جلو یا عقب بردن ویدیو با کیبورد وجود ندارد.', 'error');
                                return false;
                            }
                        }
                        
                        if (e.keyCode === 32) {
                            if (player.hasFocus()) {
                                e.preventDefault();
                                if (player.paused()) {
                                    player.play();
                                } else {
                                    player.pause();
                                }
                            }
                        }
                    });
                    
                    // جلوگیری از کلیک راست
                    player.el().addEventListener('contextmenu', function(e) {
                        e.preventDefault();
                        showMessage('امکان استفاده از منوی راست کلیک وجود ندارد.', 'error');
                        return false;
                    });
                    
                    startBtn.on('click', function() {
                        if (!isTracking) {
                            startVideoTracking(videoId);
                            isTracking = true;
                            startBtn.prop('disabled', true).text('در حال تماشا...');
                            player.play().catch(function(e) {
                                console.error('Play error:', e);
                                showMessage('خطا در پخش ویدیو', 'error');
                            });
                        }
                    });
                    
                    completeBtn.on('click', function() {
                        if (!isTracking) {
                            showMessage('لطفا ابتدا ویدیو را شروع کنید.', 'error');
                            return;
                        }
                        
                        var currentTime = Math.floor(player.currentTime());
                        var duration = player.duration();
                        
                        if (duration && currentTime / duration * 100 < completionPercentage) {
                            showMessage('برای دریافت پاداش باید حداقل ' + completionPercentage + '% ویدیو را تماشا کنید.', 'error');
                            return;
                        }
                        
                        completeVideo(videoId, currentTime);
                    });
                    
                    function startVideoTracking(vid) {
                        $.ajax({
                            url: var_ajax.ajax_url,
                            type: 'POST',
                            data: {
                                action: 'var_track_video',
                                video_id: vid,
                                duration: 0,
                                nonce: var_ajax.nonce
                            },
                            success: function(response) {
                                if (response.success) {
                                    showMessage('شروع به تماشا کردید. برای دریافت پاداش تا انتهای ویدیو بمانید.', 'info');
                                }
                            },
                            error: function(xhr, status, error) {
                                console.error('Tracking error:', error);
                            }
                        });
                    }
                    
                    function trackVideoTime(vid, time) {
                        $.ajax({
                            url: var_ajax.ajax_url,
                            type: 'POST',
                            data: {
                                action: 'var_track_video',
                                video_id: vid,
                                duration: time,
                                nonce: var_ajax.nonce
                            },
                            success: function(response) {
                                if (response.success === false && response.data.code === 'already_watched') {
                                    showMessage(response.data.message, 'error');
                                    player.pause();
                                    startBtn.prop('disabled', true).text('تماشا شده در 24 ساعت گذشته');
                                }
                            },
                            error: function(xhr, status, error) {
                                console.error('Time tracking error:', error);
                            }
                        });
                    }
                    
                    function completeVideo(vid, watchTime) {
                        completeBtn.prop('disabled', true).text('در حال پردازش...');
                        
                        $.ajax({
                            url: var_ajax.ajax_url,
                            type: 'POST',
                            data: {
                                action: 'var_complete_video',
                                video_id: vid,
                                duration: watchTime,
                                nonce: var_ajax.nonce
                            },
                            success: function(response) {
                                if (response.success) {
                                    showMessage('پاداش ' + response.data.reward + ' تومان با موفقیت دریافت شد!', 'success');
                                    completeBtn.text('پاداش دریافت شد').prop('disabled', true).removeClass('active');
                                    
                                    if (response.new_balance !== undefined) {
                                        $('.var-balance-amount').each(function() {
                                            $(this).text(response.new_balance.toLocaleString() + ' تومان');
                                        });
                                    }
                                    
                                    player.pause();
                                    
                                    startBtn.prop('disabled', true).text('تماشا شده در 24 ساعت گذشته');
                                    
                                    container.find('.var-availability-status')
                                        .removeClass('var-status-available')
                                        .addClass('var-status-watched')
                                        .html('❌ این ویدیو در 24 ساعت گذشته تماشا شده است');
                                        
                                    container.find('.var-availability-note').html(
                                        'شما این ویدیو را در 24 ساعت گذشته تماشا کرده‌اید. لطفاً 24 ساعت صبر کنید تا دوباره بتوانید آن را تماشا کنید.'
                                    );
                                    
                                } else {
                                    showMessage(response.message || 'خطا در دریافت پاداش.', 'error');
                                    completeBtn.prop('disabled', false).text('دریافت پاداش');
                                }
                            },
                            error: function(xhr, status, error) {
                                console.error('Complete error:', error);
                                showMessage('خطا در ارتباط با سرور', 'error');
                                completeBtn.prop('disabled', false).text('دریافت پاداش');
                            }
                        });
                    }
                    
                    function showMessage(text, type) {
                        var className = 'var-message var-message-' + type;
                        messagesContainer.html('<div class="' + className + '">' + text + '</div>');
                        
                        setTimeout(function() {
                            messagesContainer.find('.var-message').fadeOut();
                        }, 5000);
                    }
                    
                    function formatTime(seconds) {
                        var mins = Math.floor(seconds / 60);
                        var secs = Math.floor(seconds % 60);
                        return (mins < 10 ? '0' : '') + mins + ':' + (secs < 10 ? '0' : '') + secs;
                    }
                }
            });
            </script>
            <?php endif; ?>
            
            <style>
            .var-availability-info {
                margin: 15px 0;
                padding: 15px;
                background: #f8f9fa;
                border-radius: 8px;
                border: 1px solid #e9ecef;
            }
            
            .var-availability-status {
                font-weight: bold;
                margin-bottom: 10px;
                padding: 8px 12px;
                border-radius: 6px;
                display: inline-block;
            }
            
            .var-status-available {
                background: #d4edda;
                color: #155724;
                border: 1px solid #c3e6cb;
            }
            
            .var-status-watched {
                background: #f8d7da;
                color: #721c24;
                border: 1px solid #f5c6cb;
            }
            
            .var-availability-note {
                margin: 0;
                color: #6c757d;
                font-size: 14px;
            }
            
            .var-other-videos-btn {
                background: linear-gradient(135deg, #6c757d 0%, #495057 100%);
            }
            
            /* استایل بخش نمایش درصد پیشرفت */
            .var-progress-wrapper {
                margin: 20px 0;
                padding: 15px;
                background: #f8f9fa;
                border-radius: 8px;
                border: 1px solid #e9ecef;
            }
            
            .var-progress-info {
                display: flex;
                justify-content: space-between;
                align-items: center;
                margin-bottom: 10px;
            }
            
            .var-progress-text {
                font-size: 14px;
                color: #495057;
                font-weight: 500;
            }
            
            .var-progress-percent {
                font-size: 16px;
                font-weight: bold;
                color: #0073aa;
                background: white;
                padding: 4px 10px;
                border-radius: 20px;
                border: 1px solid #0073aa;
                min-width: 50px;
                text-align: center;
            }
            
            .var-progress-bar {
                height: 8px;
                background: #e9ecef;
                border-radius: 4px;
                overflow: hidden;
                position: relative;
            }
            
            .var-progress-fill {
                height: 100%;
                background: linear-gradient(90deg, #28a745 0%, #20c997 100%);
                border-radius: 4px;
                transition: width 0.3s ease;
            }
            
            /* استایل نوار پیشرفت VideoJS */
            .var-restricted-video .vjs-progress-control {
                pointer-events: none !important;
                opacity: 0.7 !important;
            }
            
            .var-restricted-video .vjs-play-progress {
                background: #28a745 !important;
            }
            
            .var-restricted-video .vjs-progress-holder {
                cursor: not-allowed !important;
            }
            </style>
        </div>
        <?php
		?>
<script>
jQuery(document).ready(function($) {
    // 2 ثانیه صبر کن تا ویدیو کاملاً لود شود
    setTimeout(function() {
        var videoElement = document.getElementById('var-video-<?php echo $video->id; ?>');
        
        if (videoElement) {
            var player = videojs(videoElement);
            
            // وقتی ویدیو آماده شد
            player.ready(function() {
                console.log('✅ Player ready!');
                
                // ردیابی پیشرفت هر ثانیه
                player.on('timeupdate', function() {
                    var currentTime = player.currentTime();
                    var duration = player.duration();
                    
                    // محاسبه درصد
                    var percent = (currentTime / duration) * 100;
                    
                    // به‌روزرسانی UI
                    $('.var-progress-fill').css('width', percent + '%');
                    $('.var-progress-percent').text(Math.round(percent) + '%');
                    
                    // فرمت زمان
                    var currentFormatted = formatTime(currentTime);
                    var durationFormatted = formatTime(duration);
                    $('.var-current-time').text(currentFormatted);
                    $('.var-duration').text(durationFormatted);
                });
                
                // وقتی ویدیو تمام شد
                player.on('ended', function() {
                    console.log('🎬 Video ended!');
                    completeVideo(<?php echo $video->id; ?>, player.duration());
                });
            });
        }
    }, 2000);
    
    // تابع فرمت زمان
    function formatTime(seconds) {
        var mins = Math.floor(seconds / 60);
        var secs = Math.floor(seconds % 60);
        return mins + ':' + (secs < 10 ? '0' : '') + secs;
    }
    
    // تابع تکمیل ویدیو
    function completeVideo(videoId, duration) {
        $.ajax({
            url: '<?php echo admin_url("admin-ajax.php"); ?>',
            type: 'POST',
            data: {
                action: 'var_complete_video',
                video_id: videoId,
                duration: Math.floor(duration),
                nonce: '<?php echo wp_create_nonce("var_frontend_nonce"); ?>'
            },
            success: function(response) {
                if (response.success) {
                    alert('🎉 پاداش شما ثبت شد!');
                    location.reload(); // صفحه رفرش شود
                } else {
                    alert('⚠️ ' + response.data.message);
                }
            },
            error: function() {
                alert('❌ خطا در ارتباط با سرور');
            }
        });
    }
});
</script>
<?php
        return ob_get_clean();
    }
    
    // ------------------- شورت‌کد لیست ویدیوها (با اصلاح درصد پیشرفت) -------------------
    
    public function shortcode_video_list() {
        if (!is_user_logged_in()) {
            return $this->render_login_message();
        }
        
        $user_id = get_current_user_id();
        global $wpdb;
        
        // دریافت ویدیوهای قابل مشاهده
        $query = $wpdb->prepare(
            "SELECT v.*, 
                    (SELECT COUNT(*) 
                     FROM {$wpdb->prefix}var_video_views vv 
                     WHERE vv.video_id = v.id 
                     AND vv.user_id = %d 
                     AND vv.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
                     AND vv.is_completed = 1) as watched_last_24h
             FROM {$wpdb->prefix}var_videos v
             WHERE v.status = 'active' 
             AND v.video_file IS NOT NULL
             AND v.video_file != ''
             HAVING watched_last_24h = 0
             ORDER BY v.created_at DESC",
            $user_id
        );
        
        $videos = $wpdb->get_results($query);
        
        ob_start();
        ?>
        <div class="var-video-list-page">
            <h2><?php _e('لیست ویدیوهای قابل مشاهده', 'video-ads-rewards'); ?></h2>
            
            <div class="var-list-info">
                <p class="var-info-box">
                    <?php _e('💡 هر ویدیو را فقط یک بار در 24 ساعت می‌توانید تماشا کنید. پس از تماشای کامل هر ویدیو، پاداش آن به کیف پول شما اضافه می‌شود. امکان جلو یا عقب بردن ویدیو وجود ندارد.', 'video-ads-rewards'); ?>
                </p>
            </div>
            
            <?php if (empty($videos)): ?>
                <div class="var-no-videos">
                    <div class="var-no-videos-icon">🎬</div>
                    <h3><?php _e('همه ویدیوها تماشا شده‌اند!', 'video-ads-rewards'); ?></h3>
                    <p><?php _e('شما در 24 ساعت گذشته همه ویدیوهای فعال را تماشا کرده‌اید. لطفاً 24 ساعت صبر کنید تا ویدیوهای جدید برای شما فعال شوند.', 'video-ads-rewards'); ?></p>
                    
                    <div class="var-next-available">
                        <h4><?php _e('زمان باقی‌مانده تا ویدیوهای جدید:', 'video-ads-rewards'); ?></h4>
                        <div class="var-countdown" id="var-next-available-countdown">
                            <span class="var-countdown-hours">24</span>:<span class="var-countdown-minutes">00</span>:<span class="var-countdown-seconds">00</span>
                        </div>
                    </div>
                    
                    <button class="var-btn var-refresh-btn" onclick="location.reload()">
                        <?php _e('رفرش صفحه', 'video-ads-rewards'); ?>
                    </button>
                </div>
            <?php else: ?>
                <div class="var-videos-count">
                    <p><?php echo sprintf(__('تعداد ویدیوهای قابل مشاهده: <strong>%d</strong>', 'video-ads-rewards'), count($videos)); ?></p>
                </div>
                
                <div class="var-videos-grid">
                    <?php foreach ($videos as $video): ?>
                        <div class="var-video-item" data-video-id="<?php echo $video->id; ?>">
                            <div class="var-video-thumbnail">
                                <?php if ($video->thumbnail): ?>
                                    <img src="<?php echo $this->upload_url . $video->thumbnail; ?>" 
                                         alt="<?php echo esc_attr($video->title); ?>"
                                         onerror="this.src='<?php echo VAR_PLUGIN_URL . 'assets/images/default-thumbnail.jpg'; ?>'">
                                <?php else: ?>
                                    <div class="var-default-thumbnail">
                                        <i class="var-icon var-icon-video">📹</i>
                                    </div>
                                <?php endif; ?>
                                <div class="var-video-duration">
                                    <?php echo gmdate("i:s", $video->duration ?: 0); ?>
                                </div>
                                <div class="var-video-status">
                                    <span class="var-status-available"><?php _e('قابل مشاهده', 'video-ads-rewards'); ?></span>
                                </div>
                            </div>
                            
                            <div class="var-video-info">
                                <h3><?php echo esc_html($video->title); ?></h3>
                                
                                <div class="var-video-meta">
                                    <div class="var-meta-item">
                                        <i class="var-icon var-icon-reward">💰</i>
                                        <span><?php echo number_format($video->reward); ?> <?php _e('تومان', 'video-ads-rewards'); ?></span>
                                    </div>
                                    
                                    <div class="var-meta-item">
                                        <i class="var-icon var-icon-time">⏱️</i>
                                        <span><?php echo gmdate("i:s", $video->duration ?: 0); ?></span>
                                    </div>
                                    
                                    <div class="var-meta-item">
                                        <i class="var-icon var-icon-eye">👁️</i>
                                        <span><?php echo number_format($video->views_count); ?> <?php _e('بازدید', 'video-ads-rewards'); ?></span>
                                    </div>
                                </div>
                                
                                <div class="var-video-actions">
                                    <button class="var-watch-btn var-btn" 
                                           data-video-id="<?php echo $video->id; ?>"
                                           data-video-title="<?php echo esc_attr($video->title); ?>">
                                        <?php _e('تماشای ویدیو', 'video-ads-rewards'); ?>
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                
                <div id="var-video-modal" class="var-modal">
                    <div class="var-modal-content">
                        <div class="var-modal-header">
                            <h3 id="var-modal-title"></h3>
                            <button class="var-modal-close">&times;</button>
                        </div>
                        <div class="var-modal-body">
                            <div id="var-video-player-container"></div>
                            <div class="var-modal-messages"></div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        
        <style>
        .var-video-list-page {
            padding: 20px;
            max-width: 1200px;
            margin: 0 auto;
        }
        
        .var-list-info {
            margin: 20px 0;
        }
        
        .var-info-box {
            background: #e7f3ff;
            border: 1px solid #b3d7ff;
            border-radius: 8px;
            padding: 15px;
            color: #004085;
        }
        
        .var-videos-count {
            margin: 20px 0;
            padding: 10px;
            background: #f8f9fa;
            border-radius: 8px;
            text-align: center;
        }
        
        .var-videos-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
            gap: 25px;
            margin-top: 30px;
        }
        
        .var-video-item {
            background: white;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
            transition: transform 0.3s ease, box-shadow 0.3s ease;
            border: 1px solid #eaeaea;
        }
        
        .var-video-item:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 25px rgba(0,0,0,0.15);
        }
        
        .var-video-thumbnail {
            position: relative;
            height: 180px;
            overflow: hidden;
            background: #f5f5f5;
        }
        
        .var-video-thumbnail img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform 0.3s ease;
        }
        
        .var-video-item:hover .var-video-thumbnail img {
            transform: scale(1.05);
        }
        
        .var-default-thumbnail {
            width: 100%;
            height: 100%;
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            font-size: 60px;
        }
        
        .var-video-duration {
            position: absolute;
            bottom: 10px;
            right: 10px;
            background: rgba(0,0,0,0.7);
            color: white;
            padding: 3px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: bold;
        }
        
        .var-video-status {
            position: absolute;
            top: 10px;
            right: 10px;
        }
        
        .var-status-available {
            background: #28a745;
            color: white;
            padding: 3px 8px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: bold;
        }
        
        .var-video-info {
            padding: 20px;
        }
        
        .var-video-info h3 {
            margin: 0 0 15px 0;
            font-size: 16px;
            line-height: 1.4;
            min-height: 45px;
            color: #333;
        }
        
        .var-video-meta {
            display: flex;
            flex-direction: column;
            gap: 10px;
            margin-bottom: 20px;
        }
        
        .var-meta-item {
            display: flex;
            align-items: center;
            gap: 8px;
            color: #666;
            font-size: 14px;
        }
        
        .var-icon {
            width: 20px;
            height: 20px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        
        .var-video-actions {
            text-align: center;
        }
        
        .var-watch-btn {
            width: 100%;
            padding: 10px 15px;
            background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
            color: white;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            font-weight: bold;
            transition: all 0.3s ease;
            text-decoration: none;
            display: block;
        }
        
        .var-watch-btn:hover {
            background: linear-gradient(135deg, #218838 0%, #1ba87e 100%);
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(40, 167, 69, 0.3);
            color: white;
        }
        
        .var-modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.8);
            z-index: 9999;
            overflow-y: auto;
        }
        
        .var-modal-content {
            background: white;
            margin: 50px auto;
            width: 90%;
            max-width: 800px;
            border-radius: 12px;
            overflow: hidden;
            animation: var-modal-fade 0.3s ease;
        }
        
        @keyframes var-modal-fade {
            from { opacity: 0; transform: translateY(-20px); }
            to { opacity: 1; transform: translateY(0); }
        }
        
        .var-modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 20px;
            background: #f8f9fa;
            border-bottom: 1px solid #eaeaea;
        }
        
        .var-modal-header h3 {
            margin: 0;
            color: #333;
        }
        
        .var-modal-close {
            background: none;
            border: none;
            font-size: 24px;
            cursor: pointer;
            color: #666;
            width: 30px;
            height: 30px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            transition: all 0.3s ease;
        }
        
        .var-modal-close:hover {
            background: #eaeaea;
            color: #333;
        }
        
        .var-modal-body {
            padding: 20px;
        }
        
        #var-video-player-container {
            min-height: 450px;
            background: #000;
            border-radius: 8px;
            overflow: hidden;
            margin-bottom: 20px;
        }
        
        .var-no-videos {
            text-align: center;
            padding: 60px 20px;
            background: #f8f9fa;
            border-radius: 12px;
            border: 2px dashed #dee2e6;
        }
        
        .var-no-videos-icon {
            font-size: 60px;
            margin-bottom: 20px;
        }
        
        .var-no-videos h3 {
            color: #333;
            margin-bottom: 15px;
        }
        
        .var-no-videos p {
            color: #6c757d;
            font-size: 16px;
            margin-bottom: 30px;
            max-width: 600px;
            margin-left: auto;
            margin-right: auto;
        }
        
        .var-next-available {
            margin: 30px 0;
            padding: 20px;
            background: #fff3cd;
            border: 1px solid #ffeaa7;
            border-radius: 8px;
            display: inline-block;
        }
        
        .var-next-available h4 {
            margin: 0 0 10px 0;
            color: #856404;
        }
        
        .var-countdown {
            font-size: 28px;
            font-weight: bold;
            color: #d63031;
            font-family: monospace;
        }
        
        .var-countdown span {
            padding: 5px;
            background: white;
            border-radius: 4px;
            margin: 0 2px;
        }
        
        .var-btn {
            padding: 12px 30px;
            border: none;
            border-radius: 8px;
            background: linear-gradient(135deg, #007bff 0%, #0056b3 100%);
            color: white;
            cursor: pointer;
            font-weight: bold;
            transition: all 0.3s ease;
            text-decoration: none;
            display: inline-block;
        }
        
        .var-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(0, 123, 255, 0.4);
        }
        
        .var-refresh-btn {
            background: linear-gradient(135deg, #6c757d 0%, #495057 100%);
        }
        
        .var-loading, .var-error {
            display: flex;
            align-items: center;
            justify-content: center;
            height: 450px;
            color: white;
            font-size: 18px;
            background: #333;
        }
        
        .var-progress-wrapper {
            margin: 15px 0;
            padding: 15px;
            background: #f8f9fa;
            border-radius: 8px;
            border: 1px solid #e9ecef;
        }
        
        .var-progress-info {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
        }
        
        .var-progress-text {
            font-size: 14px;
            color: #495057;
            font-weight: 500;
        }
        
        .var-progress-percent {
            font-size: 16px;
            font-weight: bold;
            color: #0073aa;
            background: white;
            padding: 4px 10px;
            border-radius: 20px;
            border: 1px solid #0073aa;
            min-width: 50px;
            text-align: center;
        }
        
        .var-progress-bar {
            height: 8px;
            background: #e9ecef;
            border-radius: 4px;
            overflow: hidden;
            position: relative;
        }
        
        .var-progress-fill {
            height: 100%;
            background: linear-gradient(90deg, #28a745 0%, #20c997 100%);
            border-radius: 4px;
            transition: width 0.3s ease;
        }
        
        .var-complete-video-btn {
            width: 100%;
            padding: 12px;
            background: linear-gradient(135deg, #28a745 0%, #1e7e34 100%);
            color: white;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            font-weight: bold;
            margin-top: 10px;
        }
        
        .var-complete-video-btn:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }
        
        .var-complete-video-btn.active {
            opacity: 1;
            cursor: pointer;
        }
        
        .var-message {
            padding: 15px;
            border-radius: 8px;
            margin: 10px 0;
            font-weight: 500;
        }
        
        .var-message-success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        
        .var-message-error {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        
        .var-message-info {
            background: #cce5ff;
            color: #004085;
            border: 1px solid #b8daff;
        }
        
        /* استایل‌های مخصوص محدودیت جلو/عقب */
        .var-restricted-player .vjs-progress-control {
            pointer-events: none !important;
            opacity: 0.7 !important;
        }
        
        .var-restricted-player .vjs-play-progress {
            background: #28a745 !important;
        }
        
        .var-restricted-player .vjs-progress-holder {
            cursor: not-allowed !important;
        }
        </style>
        
        <script>
        jQuery(document).ready(function($) {
            // تابع برای به‌روزرسانی تایمر
            function updateCountdown() {
                var countdown = $('#var-next-available-countdown');
                if (countdown.length) {
                    var hours = $('.var-countdown-hours');
                    var minutes = $('.var-countdown-minutes');
                    var seconds = $('.var-countdown-seconds');
                    
                    // اینجا می‌توانید منطق تایمر واقعی را پیاده‌سازی کنید
                    // فعلاً فقط نمایش ثابت است
                }
            }
            
            // به‌روزرسانی تایمر هر ثانیه
            setInterval(updateCountdown, 1000);
            
            $('.var-watch-btn').on('click', function(e) {
                e.preventDefault();
                
                var videoId = $(this).data('video-id');
                var videoTitle = $(this).data('video-title');
                var videoItem = $(this).closest('.var-video-item');
                
                // ابتدا بررسی می‌کنیم آیا ویدیو قابل مشاهده است
                $.ajax({
                    url: var_ajax.ajax_url,
                    type: 'POST',
                    data: {
                        action: 'var_check_video_availability',
                        video_id: videoId,
                        nonce: var_ajax.nonce
                    },
                    beforeSend: function() {
                        $(this).prop('disabled', true).text('در حال بررسی...');
                    },
                    success: function(response) {
                        if (response.success) {
                            if (response.data.available) {
                                $('#var-modal-title').text(videoTitle);
                                $('#var-video-modal').fadeIn();
                                loadVideoPlayer(videoId, videoItem);
                            } else {
                                alert(var_ajax.strings.video_watched_24h);
                                // حذف ویدیو از لیست
                                videoItem.fadeOut(300, function() {
                                    $(this).remove();
                                    checkIfNoVideos();
                                });
                            }
                        }
                    },
                    error: function() {
                        alert('خطا در بررسی دسترسی ویدیو');
                    },
                    complete: function() {
                        $(this).prop('disabled', false).text('تماشای ویدیو');
                    }
                });
            });
            
            function checkIfNoVideos() {
                if ($('.var-video-item').length === 0) {
                    $('.var-videos-grid').html(
                        '<div class="var-no-videos">' +
                        '<div class="var-no-videos-icon">🎬</div>' +
                        '<h3>همه ویدیوها تماشا شده‌اند!</h3>' +
                        '<p>شما در 24 ساعت گذشته همه ویدیوهای فعال را تماشا کرده‌اید. لطفاً 24 ساعت صبر کنید تا ویدیوهای جدید برای شما فعال شوند.</p>' +
                        '<div class="var-next-available">' +
                        '<h4>زمان باقی‌مانده تا ویدیوهای جدید:</h4>' +
                        '<div class="var-countdown" id="var-next-available-countdown">' +
                        '<span class="var-countdown-hours">24</span>:<span class="var-countdown-minutes">00</span>:<span class="var-countdown-seconds">00</span>' +
                        '</div>' +
                        '</div>' +
                        '<button class="var-btn var-refresh-btn" onclick="location.reload()">رفرش صفحه</button>' +
                        '</div>'
                    );
                }
            }
            
            $('.var-modal-close, #var-video-modal').on('click', function(e) {
                if ($(e.target).hasClass('var-modal') || $(e.target).hasClass('var-modal-close')) {
                    closeVideoModal();
                }
            });
            
            $(document).on('keydown', function(e) {
                if (e.key === 'Escape') {
                    closeVideoModal();
                }
            });
            
            function loadVideoPlayer(videoId, videoItem) {
                var container = $('#var-video-player-container');
                var messages = $('.var-modal-messages');
                
                container.html('<div class="var-loading">در حال بارگذاری ویدیو...</div>');
                messages.html('');
                
                $.ajax({
                    url: var_ajax.ajax_url,
                    type: 'POST',
                    data: {
                        action: 'var_get_video_data',
                        video_id: videoId,
                        nonce: var_ajax.nonce
                    },
                    success: function(response) {
                        if (response.success) {
                            var videoHtml = `
                                <video id="var-modal-video-${videoId}" 
                                       class="video-js vjs-default-skin vjs-big-play-centered var-restricted-player" 
                                       controls preload="auto"
                                       data-setup='{"fluid": true, "responsive": true, "playbackRates": false, "userActions": {"click": false, "doubleClick": false, "hotkeys": false}}'
                                       poster="${response.data.thumbnail}">
                                    <source src="${response.data.video_url}" type="video/mp4">
                                    <p class="vjs-no-js">
                                        برای مشاهده این ویدیو لطفا جاوااسکریپت را فعال کنید
                                    </p>
                                </video>
                                <div class="var-progress-wrapper">
                                    <div class="var-progress-info">
                                        <div class="var-progress-text">
                                            <span id="var-modal-current-time">00:00</span> / <span id="var-modal-duration">00:00</span>
                                        </div>
                                        <div class="var-progress-percent" id="var-modal-progress-percent">0%</div>
                                    </div>
                                    <div class="var-progress-bar">
                                        <div class="var-progress-fill" id="var-modal-progress-fill" style="width: 0%"></div>
                                    </div>
                                </div>
                                <button class="var-btn var-complete-video-btn" 
                                        data-video-id="${videoId}"
                                        disabled>
                                    دریافت پاداش
                                </button>
                            `;
                            
                            container.html(videoHtml);
                            initModalVideoPlayer(videoId, videoItem);
                            
                        } else {
                            if (response.data.code === 'limit_reached') {
                                alert(response.data.message);
                                videoItem.fadeOut(300, function() {
                                    $(this).remove();
                                    checkIfNoVideos();
                                });
                                closeVideoModal();
                            } else {
                                container.html('<div class="var-error">' + (response.data.message || 'خطا در بارگذاری ویدیو') + '</div>');
                            }
                        }
                    },
                    error: function() {
                        container.html('<div class="var-error">خطا در ارتباط با سرور</div>');
                    }
                });
            }
            
            function initModalVideoPlayer(videoId, videoItem) {
                var checkVideoJS = setInterval(function() {
                    if (typeof videojs !== 'undefined') {
                        clearInterval(checkVideoJS);
                        startVideoPlayer(videoId, videoItem);
                    }
                }, 100);
            }
            
            function startVideoPlayer(videoId, videoItem) {
                var player = videojs('var-modal-video-' + videoId, {
                    responsive: true,
                    fluid: true,
                    language: 'fa',
                    playbackRates: false,
                    controlBar: {
                        progressControl: true,
                        remainingTimeDisplay: true,
                        timeDivider: true,
                        durationDisplay: true,
                        currentTimeDisplay: true,
                        fullscreenToggle: true,
                        skipButtons: false
                    },
                    userActions: {
                        click: false,
                        doubleClick: false,
                        hotkeys: false
                    }
                });
                
                // غیرفعال کردن امکان اسکراب
                player.controlBar.progressControl.disable();
                
                var completeBtn = $('.var-complete-video-btn');
                var messages = $('.var-modal-messages');
                var progressPercentSpan = $('#var-modal-progress-percent');
                var progressFill = $('#var-modal-progress-fill');
                var currentTimeSpan = $('#var-modal-current-time');
                var durationSpan = $('#var-modal-duration');
                var isTracking = false;
                var completionPercentage = <?php echo get_option('var_completion_percentage', 90); ?>;
                var videoCompleted = false;
                var lastValidTime = 0;
                var lastTrackedTime = 0;
                
                // جلوگیری از تغییر زمان ویدیو
                player.on('seeking', function(e) {
                    player.currentTime(lastValidTime);
                    showMessage('امکان تغییر زمان ویدیو وجود ندارد.', 'error');
                    return false;
                });
                
                player.on('seeked', function(e) {
                    player.currentTime(lastValidTime);
                    showMessage('امکان تغییر زمان ویدیو وجود ندارد.', 'error');
                    return false;
                });
                
                // جلوگیری از استفاده از کلیدهای کیبورد برای جلو/عقب
                $(document).on('keydown', function(e) {
                    if ([37, 39, 38, 40].includes(e.keyCode)) {
                        if (player.hasFocus()) {
                            e.preventDefault();
                            e.stopPropagation();
                            showMessage('امکان جلو یا عقب بردن ویدیو با کیبورد وجود ندارد.', 'error');
                            return false;
                        }
                    }
                    
                    if (e.keyCode === 32) {
                        if (player.hasFocus()) {
                            e.preventDefault();
                            if (player.paused()) {
                                player.play();
                            } else {
                                player.pause();
                            }
                        }
                    }
                });
                
                // جلوگیری از کلیک راست
                player.el().addEventListener('contextmenu', function(e) {
                    e.preventDefault();
                    showMessage('امکان استفاده از منوی راست کلیک وجود ندارد.', 'error');
                    return false;
                });
                
                player.on('play', function() {
                    if (!isTracking) {
                        startVideoTracking(videoId);
                        isTracking = true;
                        showMessage('شروع به تماشا کردید. برای دریافت پاداش تا انتهای ویدیو بمانید.', 'info');
                    }
                });
                
                player.on('timeupdate', function() {
                    var currentTime = Math.floor(player.currentTime());
                    var duration = player.duration();
                    
                    // ذخیره آخرین زمان معتبر
                    if (currentTime >= lastValidTime) {
                        lastValidTime = currentTime;
                    } else {
                        // اگر کاربر سعی کرد عقب برگردد
                        player.currentTime(lastValidTime);
                        showMessage('امکان عقب بردن ویدیو وجود ندارد.', 'error');
                        return;
                    }
                    
                    if (duration && !isNaN(duration)) {
                        var progressPercent = (currentTime / duration) * 100;
                        
                        // به‌روزرسانی نمایشگرهای پیشرفت
                        progressPercentSpan.text(Math.floor(progressPercent) + '%');
                        progressFill.css('width', progressPercent + '%');
                        currentTimeSpan.text(formatTime(currentTime));
                        durationSpan.text(formatTime(duration));
                        
                        if (progressPercent >= completionPercentage && !videoCompleted) {
                            completeBtn.prop('disabled', false).addClass('active');
                        }
                        
                        // ردیابی زمان هر 3 ثانیه
                        if (isTracking && currentTime > lastTrackedTime + 2) {
                            trackVideoTime(videoId, currentTime);
                            lastTrackedTime = currentTime;
                        }
                    }
                });
                
                player.on('ended', function() {
                    if (isTracking) {
                        var duration = Math.floor(player.duration());
                        trackVideoTime(videoId, duration);
                        completeBtn.prop('disabled', false).addClass('active').text('دریافت پاداش');
                        videoCompleted = true;
                        showMessage('ویدیو به اتمام رسید. اکنون می‌توانید پاداش خود را دریافت کنید.', 'success');
                        progressPercentSpan.text('100%');
                        progressFill.css('width', '100%');
                    }
                });
                
                player.on('pause', function() {
                    if (isTracking) {
                        trackVideoTime(videoId, Math.floor(player.currentTime()));
                    }
                });
                
                completeBtn.on('click', function() {
                    if (!isTracking) {
                        showMessage('لطفا ابتدا ویدیو را شروع کنید.', 'error');
                        return;
                    }
                    
                    var currentTime = Math.floor(player.currentTime());
                    var duration = player.duration();
                    
                    if (duration && currentTime / duration * 100 < completionPercentage) {
                        showMessage('برای دریافت پاداش باید حداقل ' + completionPercentage + '% ویدیو را تماشا کنید.', 'error');
                        return;
                    }
                    
                    completeVideo(videoId, currentTime, videoItem);
                });
                
                function startVideoTracking(vid) {
                    $.ajax({
                        url: var_ajax.ajax_url,
                        type: 'POST',
                        data: {
                            action: 'var_track_video',
                            video_id: vid,
                            duration: 0,
                            nonce: var_ajax.nonce
                        }
                    });
                }
                
                function trackVideoTime(vid, time) {
                    $.ajax({
                        url: var_ajax.ajax_url,
                        type: 'POST',
                        data: {
                            action: 'var_track_video',
                            video_id: vid,
                            duration: time,
                            nonce: var_ajax.nonce
                        }
                    });
                }
                
                function completeVideo(vid, watchTime, item) {
                    completeBtn.prop('disabled', true).text('در حال پردازش...');
                    
                    $.ajax({
                        url: var_ajax.ajax_url,
                        type: 'POST',
                        data: {
                            action: 'var_complete_video',
                            video_id: vid,
                            duration: watchTime,
                            nonce: var_ajax.nonce
                        },
                        success: function(response) {
                            if (response.success) {
                                showMessage('پاداش ' + response.data.reward + ' تومان با موفقیت دریافت شد!', 'success');
                                
                                if (response.new_balance !== undefined) {
                                    $('.var-balance-amount').each(function() {
                                        $(this).text(response.new_balance.toLocaleString() + ' تومان');
                                    });
                                }
                                
                                setTimeout(function() {
                                    item.fadeOut(300, function() {
                                        $(this).remove();
                                        
                                        if ($('.var-video-item').length === 0) {
                                            $('.var-videos-grid').html(
                                                '<div class="var-no-videos">' +
                                                '<div class="var-no-videos-icon">🎬</div>' +
                                                '<h3>همه ویدیوها تماشا شده‌اند!</h3>' +
                                                '<p>شما در 24 ساعت گذشته همه ویدیوهای فعال را تماشا کرده‌اید. لطفاً 24 ساعت صبر کنید تا ویدیوهای جدید برای شما فعال شوند.</p>' +
                                                '<div class="var-next-available">' +
                                                '<h4>زمان باقی‌مانده تا ویدیوهای جدید:</h4>' +
                                                '<div class="var-countdown" id="var-next-available-countdown">' +
                                                '<span class="var-countdown-hours">24</span>:<span class="var-countdown-minutes">00</span>:<span class="var-countdown-seconds">00</span>' +
                                                '</div>' +
                                                '</div>' +
                                                '<button class="var-btn var-refresh-btn" onclick="location.reload()">رفرش صفحه</button>' +
                                                '</div>'
                                            );
                                        }
                                    });
                                    
                                    setTimeout(closeVideoModal, 2000);
                                }, 1500);
                                
                            } else {
                                showMessage(response.message || 'خطا در دریافت پاداش.', 'error');
                                completeBtn.prop('disabled', false).text('دریافت پاداش');
                            }
                        },
                        error: function() {
                            showMessage('خطا در ارتباط با سرور', 'error');
                            completeBtn.prop('disabled', false).text('دریافت پاداش');
                        }
                    });
                }
                
                function showMessage(text, type) {
                    var className = 'var-message var-message-' + type;
                    messages.html('<div class="' + className + '">' + text + '</div>');
                    
                    setTimeout(function() {
                        messages.find('.var-message').fadeOut();
                    }, 5000);
                }
                
                function formatTime(seconds) {
                    var mins = Math.floor(seconds / 60);
                    var secs = Math.floor(seconds % 60);
                    return (mins < 10 ? '0' : '') + mins + ':' + (secs < 10 ? '0' : '') + secs;
                }
            }
            
            function closeVideoModal() {
                var player = videojs.getPlayer('var-modal-video-' + $('.var-complete-video-btn').data('video-id'));
                if (player) {
                    player.dispose();
                }
                
                $('#var-video-modal').fadeOut();
                $('#var-video-player-container').html('');
                $('.var-modal-messages').html('');
            }
        });
        </script>
        <?php
        return ob_get_clean();
    }
    private function render_login_message() {
        ob_start();
        ?>
        <div class="var-login-required">
            <h3><?php _e('ورود به سیستم', 'video-ads-rewards'); ?></h3>
            <p><?php _e('برای استفاده از سیستم تبلیغات ویدیویی و کسب درآمد، باید وارد حساب کاربری خود شوید.', 'video-ads-rewards'); ?></p>
            <div class="var-login-actions">
                <a href="/custom-login.php" class="var-btn var-login-btn">
                    <?php _e('ورود به حساب', 'video-ads-rewards'); ?>
                </a>
                <?php if (get_option('users_can_register')): ?>
                    <a href="<?php echo wp_registration_url(); ?>" class="var-btn var-register-btn">
                        <?php _e('ثبت نام جدید', 'video-ads-rewards'); ?>
                    </a>
                <?php endif; ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }
    public function shortcode_stats() {
        if (!is_user_logged_in()) {
            return $this->render_login_message();
        }
        
        $user_id = get_current_user_id();
        global $wpdb;
        
        // آمار کاربر
        $total_views = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views WHERE user_id = %d",
            $user_id
        ));
        
        $total_completed = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views WHERE user_id = %d AND is_completed = 1",
            $user_id
        ));
        
        $total_earned = $wpdb->get_var($wpdb->prepare(
            "SELECT SUM(reward_earned) FROM {$wpdb->prefix}var_video_views WHERE user_id = %d AND is_completed = 1",
            $user_id
        ));
        
        $total_earned = $total_earned ?: 0;
        
        // آمار روزانه 7 روز گذشته
        $seven_days_ago = date('Y-m-d', strtotime('-7 days'));
        $daily_stats = $wpdb->get_results($wpdb->prepare(
            "SELECT DATE(created_at) as date, 
                    COUNT(*) as views,
                    SUM(CASE WHEN is_completed = 1 THEN 1 ELSE 0 END) as completed,
                    SUM(CASE WHEN is_completed = 1 THEN reward_earned ELSE 0 END) as earnings
             FROM {$wpdb->prefix}var_video_views 
             WHERE user_id = %d AND created_at >= %s
             GROUP BY DATE(created_at)
             ORDER BY date DESC",
            $user_id, $seven_days_ago
        ));
        
        ob_start();
        ?>
        <div class="var-user-stats">
            <h2><?php _e('آمار شخصی شما', 'video-ads-rewards'); ?></h2>
            
            <div class="var-stats-summary">
                <div class="var-stat-card">
                    <h3><?php echo number_format($total_views); ?></h3>
                    <p><?php _e('کل بازدیدها', 'video-ads-rewards'); ?></p>
                </div>
                
                <div class="var-stat-card">
                    <h3><?php echo number_format($total_completed); ?></h3>
                    <p><?php _e('ویدیوهای کامل شده', 'video-ads-rewards'); ?></p>
                </div>
                
                <div class="var-stat-card">
                    <h3><?php echo number_format($total_earned); ?></h3>
                    <p><?php _e('کل درآمد', 'video-ads-rewards'); ?></p>
                </div>
            </div>
            
            <div class="var-daily-stats">
                <h3><?php _e('آمار 7 روز گذشته', 'video-ads-rewards'); ?></h3>
                <table class="var-stats-table">
                    <thead>
                        <tr>
                            <th><?php _e('تاریخ', 'video-ads-rewards'); ?></th>
                            <th><?php _e('تعداد بازدید', 'video-ads-rewards'); ?></th>
                            <th><?php _e('تعداد کامل شده', 'video-ads-rewards'); ?></th>
                            <th><?php _e('درآمد روز', 'video-ads-rewards'); ?></th>
                        </tr>
                        </thead>
                        <tbody>
                            <?php if ($daily_stats): ?>
                                <?php foreach ($daily_stats as $day): ?>
                                    <tr>
                                        <td><?php echo date_i18n('Y/m-d', strtotime($day->date)); ?></td>
                                        <td><?php echo number_format($day->views); ?></td>
                                        <td><?php echo number_format($day->completed); ?></td>
                                        <td><?php echo number_format($day->earnings); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="4"><?php _e('آمار روزانه‌ای یافت نشد.', 'video-ads-rewards'); ?></td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            
            <style>
            .var-user-stats {
                padding: 20px;
                max-width: 800px;
                margin: 0 auto;
            }
            
            .var-stats-summary {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
                gap: 20px;
                margin: 30px 0;
            }
            
            .var-stat-card {
                background: white;
                border-radius: 8px;
                padding: 25px;
                text-align: center;
                box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            }
            
            .var-stat-card h3 {
                font-size: 32px;
                color: #0073aa;
                margin: 0 0 10px 0;
            }
            
            .var-stat-card p {
                color: #666;
                margin: 0;
                font-size: 16px;
            }
            
            .var-daily-stats {
                background: white;
                border-radius: 8px;
                padding: 25px;
                margin: 30px 0;
                box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            }
            
            .var-stats-table {
                width: 100%;
                border-collapse: collapse;
                margin-top: 20px;
            }
            
            .var-stats-table th,
            .var-stats-table td {
                padding: 12px 15px;
                border-bottom: 1px solid #eaeaea;
                text-align: center;
            }
            
            .var-stats-table th {
                background: #f8f9fa;
                font-weight: 600;
                color: #495057;
            }
            </style>
            <?php
            return ob_get_clean();
        }
        
        // ------------------- توابع Ajax -------------------
        
        
        
   private function get_next_available_video_for_user($user_id) {
        global $wpdb;
        
        // بررسی ویدیوهای فعال
        $query = $wpdb->prepare(
            "SELECT v.* FROM {$wpdb->prefix}var_videos v
            WHERE v.status = 'active' 
            AND v.video_file IS NOT NULL
            AND v.video_file != ''
            AND NOT EXISTS (
                SELECT 1 FROM {$wpdb->prefix}var_video_views vv
                WHERE vv.video_id = v.id 
                AND vv.user_id = %d 
                AND vv.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
                AND vv.is_completed = 1
            )
            ORDER BY RAND() 
            LIMIT 1",
            $user_id
        );
        
        $video = $wpdb->get_row($query);
        
        // اگر ویدیویی پیدا نشد، ویدیوهایی که مدت زیادی از آخرین مشاهده آنها گذشته را بررسی می‌کنیم
        if (!$video) {
            $query = $wpdb->prepare(
                "SELECT v.*, 
                       MAX(vv.created_at) as last_watched,
                       TIMESTAMPDIFF(HOUR, MAX(vv.created_at), NOW()) as hours_since_last_watch
                FROM {$wpdb->prefix}var_videos v
                LEFT JOIN {$wpdb->prefix}var_video_views vv ON v.id = vv.video_id AND vv.user_id = %d AND vv.is_completed = 1
                WHERE v.status = 'active' 
                AND v.video_file IS NOT NULL
                AND v.video_file != ''
                GROUP BY v.id
                HAVING hours_since_last_watch >= 24 OR hours_since_last_watch IS NULL
                ORDER BY hours_since_last_watch DESC, RAND()
                LIMIT 1",
                $user_id
            );
            
            $video = $wpdb->get_row($query);
        }
        
        return $video;
    }
    public function ajax_check_video_availability() {
        if (!is_user_logged_in()) {
            wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
        }
        
        if (!wp_verify_nonce($_POST['nonce'], 'var_frontend_nonce')) {
            wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
        }
        
        $video_id = intval($_POST['video_id']);
        $user_id = get_current_user_id();
        
        $is_available = $this->is_video_available_for_user($video_id, $user_id);
        
        if ($is_available) {
            wp_send_json_success(array(
                'available' => true,
                'message' => __('ویدیو قابل مشاهده است.', 'video-ads-rewards')
            ));
        } else {
            wp_send_json_success(array(
                'available' => false,
                'message' => __('این ویدیو در 24 ساعت گذشته مشاهده شده است.', 'video-ads-rewards')
            ));
        }
    }
    
    public function ajax_reset_video_session() {
        if (isset($_SESSION['var_watched_videos'])) {
            unset($_SESSION['var_watched_videos']);
        }
        if (isset($_SESSION['var_current_video_id'])) {
            unset($_SESSION['var_current_video_id']);
        }
        wp_send_json_success(array('message' => 'Session reset successfully'));
    }
    
    public function ajax_get_next_video() {
        if (!is_user_logged_in()) {
            wp_send_json_error(array('message' => 'لطفاً ابتدا وارد شوید.'));
        }
        
        $user_id = get_current_user_id();
        global $wpdb;
        
        $video = $this->get_next_available_video_for_user($user_id);
        
        if ($video) {
            wp_send_json_success(array(
                'video_id' => $video->id,
                'title' => $video->title,
                'reward' => $video->reward,
                'duration' => $video->duration,
                'available' => true
            ));
        } else {
            wp_send_json_success(array(
                'available' => false,
                'message' => 'هیچ ویدیوی فعالی برای شما موجود نیست.'
            ));
        }
    }
    
    public function ajax_get_video_data() {
        if (!is_user_logged_in()) {
            wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
        }
        
        if (!wp_verify_nonce($_POST['nonce'], 'var_frontend_nonce')) {
            wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
        }
        
        $video_id = intval($_POST['video_id']);
        $user_id = get_current_user_id();
        global $wpdb;
        
        // ابتدا بررسی می‌کنیم آیا ویدیو قابل مشاهده است یا نه
        $is_available = $this->is_video_available_for_user($video_id, $user_id);
        
        if (!$is_available) {
            wp_send_json_error(array(
                'message' => __('شما در 24 ساعت گذشته این ویدیو را تماشا کرده‌اید. لطفاً 24 ساعت صبر کنید.', 'video-ads-rewards'),
                'code' => 'limit_reached'
            ));
        }
        
        $video = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}var_videos WHERE id = %d AND status = 'active'",
            $video_id
        ));
        
        if (!$video) {
            wp_send_json_error(array('message' => __('ویدیو یافت نشد.', 'video-ads-rewards')));
        }
        
        $video_url = $video->video_file ? $this->upload_url . $video->video_file : '';
        $thumbnail_url = $video->thumbnail ? $this->upload_url . $video->thumbnail : '';
        
        if (empty($video_url)) {
            wp_send_json_error(array('message' => __('فایل ویدیو آپلود نشده است.', 'video-ads-rewards')));
        }
        
        // ذخیره در session که کاربر این ویدیو را مشاهده می‌کند
        if (!isset($_SESSION['var_current_video_id'])) {
            $_SESSION['var_current_video_id'] = $video_id;
        }
        
        wp_send_json_success(array(
            'video_id' => $video->id,
            'title' => $video->title,
            'video_url' => $video_url,
            'thumbnail' => $thumbnail_url,
            'reward' => number_format($video->reward),
            'duration' => $video->duration,
            'daily_limit' => $video->daily_limit,
            'available' => true
        ));
    }
    
    public function ajax_nopriv_get_video_data() {
        wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
    }
    
    // تابع اصلی برای بررسی دسترسی به ویدیو
    private function is_video_available_for_user($video_id, $user_id) {
        global $wpdb;
        
        // بررسی در 24 ساعت گذشته
        $last_24_hours = date('Y-m-d H:i:s', strtotime('-24 hours'));
        
        $views_last_24h = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views 
            WHERE user_id = %d 
            AND video_id = %d 
            AND created_at >= %s 
            AND is_completed = 1",
            $user_id, $video_id, $last_24_hours
        ));
        
        // اگر در 24 ساعت گذشته دیده شده باشد، در دسترس نیست
        return $views_last_24h == 0;
    }
    
    // تابع بهینه شده برای دریافت ویدیوی بعدی
	
        
        // ------------------- توابع Ajax جدید برای واریز و برداشت -------------------
        
        public function ajax_withdraw_request() {
            if (!is_user_logged_in()) {
                wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
            }
            
            if (!wp_verify_nonce($_POST['nonce'], 'var_frontend_nonce')) {
                wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
            }
            
            $user_id = get_current_user_id();
            $amount = floatval($_POST['amount']);
            $method = sanitize_text_field($_POST['method']);
            $details = sanitize_textarea_field($_POST['details']);
            $description = sanitize_textarea_field($_POST['description']);
            
            global $wpdb;
            
            // بررسی حداقل مبلغ برداشت
            $minimum_withdrawal = get_option('var_minimum_withdrawal', 10000);
            if ($amount < $minimum_withdrawal) {
                wp_send_json_error(array(
                    'message' => sprintf(__('حداقل مبلغ برداشت %s تومان است.', 'video-ads-rewards'), number_format($minimum_withdrawal))
                ));
            }
            
            // بررسی موجودی کافی
            $wallet = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
                $user_id
            ));
            
            if (!$wallet) {
                wp_send_json_error(array('message' => __('کیف پول شما یافت نشد.', 'video-ads-rewards')));
            }
            
            if (floatval($wallet->balance) < $amount) {
                wp_send_json_error(array('message' => __('موجودی شما کافی نیست.', 'video-ads-rewards')));
            }
            
            // کسر از موجودی
            $new_balance = floatval($wallet->balance) - $amount;
            $new_withdrawn = floatval($wallet->total_withdrawn) + $amount;
            
            $wpdb->update(
                "{$wpdb->prefix}var_wallets",
                array(
                    'balance' => $new_balance,
                    'total_withdrawn' => $new_withdrawn
                ),
                array('user_id' => $user_id)
            );
            
            // ثبت تراکنش
            $desc = sprintf(__('برداشت از کیف پول - روش: %s | جزئیات: %s', 'video-ads-rewards'), $method, $details);
            if (!empty($description)) {
                $desc .= ' | ' . $description;
            }
            
            $wpdb->insert("{$wpdb->prefix}var_transactions", array(
                'user_id' => $user_id,
                'amount' => $amount,
                'type' => 'debit',
                'description' => $desc,
                'status' => 'pending', // در انتظار تایید مدیر
                'created_at' => current_time('mysql')
            ));
            
            wp_send_json_success(array(
                'message' => __('درخواست برداشت شما با موفقیت ثبت شد. پس از تایید مدیر، مبلغ به حساب شما واریز خواهد شد.', 'video-ads-rewards'),
                'new_balance' => $new_balance,
                'new_withdrawn' => $new_withdrawn
            ));
        }
        public function ajax_reject_deposit() {
            if (!current_user_can('manage_options')) {
                wp_send_json_error(array('message' => __('دسترسی غیرمجاز.', 'video-ads-rewards')));
            }
            
            if (!wp_verify_nonce($_POST['nonce'], 'var_admin_nonce')) {
                wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
            }
            
            $transaction_id = intval($_POST['transaction_id']);
            $user_id = intval($_POST['user_id']);
            $reason = sanitize_textarea_field($_POST['reason']);
            
            global $wpdb;
            
            // دریافت اطلاعات تراکنش
            $transaction = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}var_transactions WHERE id = %d",
                $transaction_id
            ));
            
            if (!$transaction || $transaction->type != 'deposit' || $transaction->status != 'pending') {
                wp_send_json_error(array('message' => __('تراکنش نامعتبر.', 'video-ads-rewards')));
            }
            
            // رد تراکنش
            $description = $transaction->description . ' | ' . __('رد شده توسط مدیر، دلیل: ', 'video-ads-rewards') . $reason;
            
            $wpdb->update(
                "{$wpdb->prefix}var_transactions",
                array(
                    'status' => 'failed',
                    'description' => $description
                ),
                array('id' => $transaction_id)
            );
            
            wp_send_json_success(array('message' => __('درخواست واریز با موفقیت رد شد.', 'video-ads-rewards')));
        }
        
        public function ajax_nopriv_withdraw_request() {
            wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
        }
        
        public function ajax_nopriv_deposit_request() {
            wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
        }
        
        public function ajax_nopriv_track_video() {
            wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
        }
        
        public function ajax_nopriv_complete_video() {
            wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
        }
        
        // ------------------- سایر توابع Ajax -------------------
        /**
 * ردیابی پیشرفت ویدیو به صورت دوره‌ای
 */
public function ajax_track_video_progress() {
    if (!is_user_logged_in()) {
        wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
    }
    
    if (!wp_verify_nonce($_POST['nonce'], 'var_frontend_nonce')) {
        wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
    }
    
    $user_id = get_current_user_id();
    $video_id = intval($_POST['video_id']);
    $current_time = intval($_POST['current_time']);
    $duration = intval($_POST['duration']);
    
    global $wpdb;
    
    $today = date('Y-m-d');
    
    // بررسی اگر رکوردی وجود دارد
    $existing = $wpdb->get_row($wpdb->prepare(
        "SELECT id, watch_time FROM {$wpdb->prefix}var_video_views 
        WHERE user_id = %d AND video_id = %d AND view_date = %s",
        $user_id, $video_id, $today
    ));
    
    if ($existing) {
        // اگر زمان فعلی بیشتر از زمان ذخیره شده است، به‌روزرسانی کن
        if ($current_time > $existing->watch_time) {
            $wpdb->update(
                "{$wpdb->prefix}var_video_views",
                array(
                    'watch_time' => $current_time,
                    'updated_at' => current_time('mysql')
                ),
                array('id' => $existing->id)
            );
        }
    } else {
        // ایجاد رکورد جدید
        $wpdb->insert("{$wpdb->prefix}var_video_views", array(
            'user_id' => $user_id,
            'video_id' => $video_id,
            'view_date' => $today,
            'watch_time' => $current_time,
            'created_at' => current_time('mysql'),
            'updated_at' => current_time('mysql')
        ));
    }
    
    // محاسبه درصد پیشرفت
    $percentage = $duration > 0 ? round(($current_time / $duration) * 100, 1) : 0;
    
    wp_send_json_success(array(
        'percentage' => $percentage,
        'current_time' => $current_time,
        'duration' => $duration
    ));
}
        public function ajax_check_daily_limit() {
            if (!is_user_logged_in()) {
                wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
            }
            
            if (!wp_verify_nonce($_POST['nonce'], 'var_frontend_nonce')) {
                wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
            }
            
            $user_id = get_current_user_id();
            $video_id = intval($_POST['video_id']);
            
            global $wpdb;
            
            // بررسی 24 ساعت گذشته
            $last_24_hours = date('Y-m-d H:i:s', strtotime('-24 hours'));
            $views_last_24h = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views 
                WHERE user_id = %d AND video_id = %d AND created_at >= %s AND is_completed = 1",
                $user_id, $video_id, $last_24_hours
            ));
            
            $available = ($views_last_24h == 0);
            
            wp_send_json_success(array(
                'available' => $available,
                'views_last_24h' => $views_last_24h
            ));
        }
        
public function ajax_get_user_stats() {
    if (!is_user_logged_in()) {
        wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
    }
    
    if (!wp_verify_nonce($_POST['nonce'], 'var_frontend_nonce')) {
        wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
    }
    
    $user_id = get_current_user_id();
    global $wpdb;
    
    // دریافت اطلاعات کیف پول
    $wallet = $wpdb->get_row($wpdb->prepare(
        "SELECT balance, total_earned, referral_earnings FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
        $user_id
    ));
    
    // تعداد ویدیوهای امروز
    $today = date('Y-m-d');
    $today_videos = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views 
        WHERE user_id = %d AND view_date = %s AND is_completed = 1",
        $user_id, $today
    )) ?: 0;
    
    // درآمد امروز
    $today_earnings = $wpdb->get_var($wpdb->prepare(
        "SELECT SUM(reward_earned) FROM {$wpdb->prefix}var_video_views 
        WHERE user_id = %d AND view_date = %s AND is_completed = 1",
        $user_id, $today
    )) ?: 0;
    
    // آمار زیرمجموعه
    $referral_stats = $this->get_user_referral_stats($user_id);
    
    // اطلاعات پلن
    $user_plan = $this->get_user_plan($user_id);
    
    wp_send_json_success(array(
        'balance' => $wallet ? floatval($wallet->balance) : 0,
        'total_earned' => $wallet ? floatval($wallet->total_earned) : 0,
        'referral_earnings' => $wallet && isset($wallet->referral_earnings) ? floatval($wallet->referral_earnings) : 0,
        'today_videos' => intval($today_videos),
        'today_earnings' => floatval($today_earnings),
        'referral_stats' => $referral_stats,
        'user_plan' => $user_plan
    ));
}
        
        public function ajax_load_more_transactions() {
            if (!is_user_logged_in()) {
                wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
            }
            
            if (!wp_verify_nonce($_POST['nonce'], 'var_frontend_nonce')) {
                wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
            }
            
            $user_id = get_current_user_id();
            $page = isset($_POST['page']) ? intval($_POST['page']) : 1;
            $per_page = 10;
            $offset = ($page - 1) * $per_page;
            
            global $wpdb;
            
            $transactions = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}var_transactions 
                WHERE user_id = %d 
                ORDER BY created_at DESC 
                LIMIT %d, %d",
                $user_id, $offset, $per_page
            ));
            
            $html = '';
            if ($transactions) {
                foreach ($transactions as $transaction) {
                    $type_class = $transaction->type == 'credit' || $transaction->type == 'deposit' ? 'var-amount-positive' : 'var-amount-negative';
                    $type_sign = $transaction->type == 'credit' || $transaction->type == 'deposit' ? '+' : '-';
                    
                    $html .= '<tr class="var-transaction-' . $transaction->type . '">';
                    $html .= '<td>' . date_i18n('Y/m/d H:i', strtotime($transaction->created_at)) . '</td>';
                    $html .= '<td><span class="var-transaction-type var-type-' . $transaction->type . '">';
                    $html .= ($transaction->type == 'credit' ? 'واریز (پاداش)' : ($transaction->type == 'debit' ? 'برداشت' : 'سپرده'));
                    $html .= '</span></td>';
                    $html .= '<td class="' . $type_class . '">' . $type_sign . number_format($transaction->amount) . ' تومان</td>';
                    $html .= '<td>' . esc_html($transaction->description) . '</td>';
                    $html .= '<td><span class="var-transaction-status var-status-' . $transaction->status . '">';
                    $html .= ($transaction->status == 'completed' ? 'تکمیل شده' : ($transaction->status == 'pending' ? 'در انتظار' : 'ناموفق'));
                    $html .= '</span></td>';
                    $html .= '</tr>';
                }
            }
            
            // بررسی آیا تراکنش بیشتری وجود دارد
            $total = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}var_transactions WHERE user_id = %d",
                $user_id
            ));
            
            $has_more = ($offset + $per_page) < $total;
            
            wp_send_json_success(array(
                'html' => $html,
                'has_more' => $has_more
            ));
        }
        
        public function ajax_nopriv_load_more_transactions() {
            wp_send_json_error(array('message' => __('لطفاً ابتدا وارد شوید.', 'video-ads-rewards')));
        }
        
        // ------------------- توابع Ajax ادمین -------------------
        
        public function ajax_handle_video_upload() {
            if (!current_user_can('manage_options')) {
                wp_send_json_error(array('message' => __('دسترسی غیرمجاز.', 'video-ads-rewards')));
            }
            
            if (!wp_verify_nonce($_POST['nonce'], 'var_admin_nonce')) {
                wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
            }
            
            $video_id = intval($_POST['video_id']);
            
            if (isset($_FILES['video_file']) && $_FILES['video_file']['error'] == 0) {
                if ($this->handle_video_upload($video_id, $_FILES['video_file'])) {
                    wp_send_json_success(array('message' => __('فایل ویدیو با موفقیت آپلود شد.', 'video-ads-rewards')));
                } else {
                    wp_send_json_error(array('message' => __('خطا در آپلود فایل ویدیو.', 'video-ads-rewards')));
                }
            }
            
            if (isset($_FILES['thumbnail']) && $_FILES['thumbnail']['error'] == 0) {
                if ($this->handle_thumbnail_upload($video_id, $_FILES['thumbnail'])) {
                    wp_send_json_success(array('message' => __('تصویر پیش‌نمایش با موفقیت آپلود شد.', 'video-ads-rewards')));
                } else {
                    wp_send_json_error(array('message' => __('خطا در آپلود تصویر پیش‌نمایش.', 'video-ads-rewards')));
                }
            }
            
            wp_send_json_error(array('message' => __('هیچ فایلی ارسال نشده است.', 'video-ads-rewards')));
        }
        
        public function ajax_toggle_video() {
            if (!current_user_can('manage_options')) {
                wp_send_json_error(array('message' => __('دسترسی غیرمجاز.', 'video-ads-rewards')));
            }
            
            if (!wp_verify_nonce($_POST['nonce'], 'var_admin_nonce')) {
                wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
            }
            
            $video_id = intval($_POST['video_id']);
            $status = sanitize_text_field($_POST['status']);
            
            global $wpdb;
            
            $result = $wpdb->update(
                "{$wpdb->prefix}var_videos",
                array('status' => $status),
                array('id' => $video_id)
            );
            
            if ($result !== false) {
                wp_send_json_success(array('message' => __('وضعیت ویدیو با موفقیت تغییر کرد.', 'video-ads-rewards')));
            } else {
                wp_send_json_error(array('message' => __('خطا در تغییر وضعیت ویدیو.', 'video-ads-rewards')));
            }
        }
        
        public function ajax_delete_video() {
            if (!current_user_can('manage_options')) {
                wp_send_json_error(array('message' => __('دسترسی غیرمجاز.', 'video-ads-rewards')));
            }
            
            if (!wp_verify_nonce($_POST['nonce'], 'var_admin_nonce')) {
                wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
            }
            
            $video_id = intval($_POST['video_id']);
            
            global $wpdb;
            
            // حذف فایل‌های ویدیو از سرور
            $video = $wpdb->get_row($wpdb->prepare(
                "SELECT video_file, thumbnail FROM {$wpdb->prefix}var_videos WHERE id = %d",
                $video_id
            ));
            
            if ($video) {
                if ($video->video_file && file_exists($this->upload_dir . $video->video_file)) {
                    unlink($this->upload_dir . $video->video_file);
                }
                if ($video->thumbnail && file_exists($this->upload_dir . $video->thumbnail)) {
                    unlink($this->upload_dir . $video->thumbnail);
                }
            }
            
            // حذف از دیتابیس
            $wpdb->delete("{$wpdb->prefix}var_videos", array('id' => $video_id));
            $wpdb->delete("{$wpdb->prefix}var_video_views", array('video_id' => $video_id));
            
            wp_send_json_success(array('message' => __('ویدیو با موفقیت حذف شد.', 'video-ads-rewards')));
        }
        
        public function ajax_update_balance() {
            if (!current_user_can('manage_options')) {
                wp_send_json_error(array('message' => __('دسترسی غیرمجاز.', 'video-ads-rewards')));
            }
            
            if (!wp_verify_nonce($_POST['nonce'], 'var_admin_nonce')) {
                wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
            }
            
            $user_id = intval($_POST['user_id']);
            $new_balance = floatval($_POST['new_balance']);
            $reason = sanitize_textarea_field($_POST['reason']);
            
            global $wpdb;
            
            // دریافت موجودی فعلی
            $wallet = $wpdb->get_row($wpdb->prepare(
                "SELECT balance FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
                $user_id
            ));
            
            if (!$wallet) {
                $wpdb->insert("{$wpdb->prefix}var_wallets", array('user_id' => $user_id));
                $old_balance = 0;
            } else {
                $old_balance = floatval($wallet->balance);
            }
            
            // محاسبه اختلاف
            $difference = $new_balance - $old_balance;
            
            // به‌روزرسانی موجودی
            $wpdb->update(
                "{$wpdb->prefix}var_wallets",
                array('balance' => $new_balance),
                array('user_id' => $user_id)
            );
            
            // ثبت تراکنش اگر تغییری ایجاد شده
            if ($difference != 0) {
                $type = $difference > 0 ? 'deposit' : 'debit';
                $desc = __('تغییر موجودی توسط مدیر', 'video-ads-rewards');
                if (!empty($reason)) {
                    $desc .= ' - ' . $reason;
                }
                $desc .= ' (قدیم: ' . number_format($old_balance) . ' تومان، جدید: ' . number_format($new_balance) . ' تومان)';
                
                $wpdb->insert("{$wpdb->prefix}var_transactions", array(
                    'user_id' => $user_id,
                    'amount' => abs($difference),
                    'type' => $type,
                    'description' => $desc,
                    'status' => 'completed',
                    'created_at' => current_time('mysql')
                ));
            }
            
            wp_send_json_success(array('message' => __('موجودی کیف پول با موفقیت به‌روزرسانی شد.', 'video-ads-rewards')));
        }
        
        public function ajax_get_video_stats() {
            if (!current_user_can('manage_options')) {
                wp_send_json_error(array('message' => __('دسترسی غیرمجاز.', 'video-ads-rewards')));
            }
            
            if (!wp_verify_nonce($_POST['nonce'], 'var_admin_nonce')) {
                wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
            }
            
            $video_id = intval($_POST['video_id']);
            
            global $wpdb;
            
            $stats = $wpdb->get_row($wpdb->prepare(
                "SELECT 
                    COUNT(*) as total_views,
                    SUM(CASE WHEN is_completed = 1 THEN 1 ELSE 0 END) as completed_views,
                    SUM(reward_earned) as total_rewards,
                    COUNT(DISTINCT user_id) as unique_users
                 FROM {$wpdb->prefix}var_video_views 
                 WHERE video_id = %d",
                $video_id
            ));
            
            wp_send_json_success(array(
                'stats' => $stats
            ));
        }
        
        public function ajax_deposit_funds() {
            if (!current_user_can('manage_options')) {
                wp_send_json_error(array('message' => __('دسترسی غیرمجاز.', 'video-ads-rewards')));
            }
            
            if (!wp_verify_nonce($_POST['nonce'], 'var_admin_nonce')) {
                wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
            }
            
            $user_id = intval($_POST['user_id']);
            $amount = floatval($_POST['amount']);
            $description = sanitize_textarea_field($_POST['description']);
            
            global $wpdb;
            
            // دریافت یا ایجاد کیف پول
            $wallet = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
                $user_id
            ));
            
            if (!$wallet) {
                $wpdb->insert("{$wpdb->prefix}var_wallets", array('user_id' => $user_id));
                $current_balance = 0;
                $total_deposited = 0;
            } else {
                $current_balance = floatval($wallet->balance);
                $total_deposited = floatval($wallet->total_deposited);
            }
            
            // افزایش موجودی
            $new_balance = $current_balance + $amount;
            $new_deposited = $total_deposited + $amount;
            
            $wpdb->update(
                "{$wpdb->prefix}var_wallets",
                array(
                    'balance' => $new_balance,
                    'total_deposited' => $new_deposited
                ),
                array('user_id' => $user_id)
            );
            
            // ثبت تراکنش
            $desc = __('واریز توسط مدیر', 'video-ads-rewards');
            if (!empty($description)) {
                $desc .= ' - ' . $description;
            }
            
            $wpdb->insert("{$wpdb->prefix}var_transactions", array(
                'user_id' => $user_id,
                'amount' => $amount,
                'type' => 'deposit',
                'description' => $desc,
                'status' => 'completed',
                'created_at' => current_time('mysql')
            ));
            
            wp_send_json_success(array(
                'message' => __('مبلغ با موفقیت به کیف پول کاربر واریز شد.', 'video-ads-rewards'),
                'new_balance' => $new_balance
            ));
        }
        
        public function ajax_approve_withdrawal() {
            if (!current_user_can('manage_options')) {
                wp_send_json_error(array('message' => __('دسترسی غیرمجاز.', 'video-ads-rewards')));
            }
            
            if (!wp_verify_nonce($_POST['nonce'], 'var_admin_nonce')) {
                wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
            }
            
            $transaction_id = intval($_POST['transaction_id']);
            $user_id = intval($_POST['user_id']);
            
            global $wpdb;
            
            // دریافت اطلاعات تراکنش
            $transaction = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}var_transactions WHERE id = %d",
                $transaction_id
            ));
            
            if (!$transaction || $transaction->type != 'debit' || $transaction->status != 'pending') {
                wp_send_json_error(array('message' => __('تراکنش نامعتبر.', 'video-ads-rewards')));
            }
            
            // تایید تراکنش
            $wpdb->update(
                "{$wpdb->prefix}var_transactions",
                array('status' => 'completed'),
                array('id' => $transaction_id)
            );
            
            wp_send_json_success(array('message' => __('درخواست برداشت با موفقیت تایید شد.', 'video-ads-rewards')));
        }
/**
 * شورت‌کد برای صفحه خرید پلن
 */
public function shortcode_ultimate_plans() {
    if (!is_user_logged_in()) {
        return '<div style="text-align: center; padding: 40px;">لطفاً وارد شوید</div>';
    }
    
    $user_id = get_current_user_id();
    global $wpdb;
    
    // دریافت موجودی
    $wallet = $wpdb->get_row($wpdb->prepare(
        "SELECT balance FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
        $user_id
    ));
    $balance = $wallet ? floatval($wallet->balance) : 0;
    
    // بررسی آیا کاربر در ۳۰ روز گذشته پلن خریده
    $thirty_days_ago = date('Y-m-d H:i:s', strtotime('-30 days'));
    $recent_purchase = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_transactions 
         WHERE user_id = %d 
         AND type = 'debit' 
         AND description LIKE %s 
         AND created_at >= %s
         ORDER BY created_at DESC 
         LIMIT 1",
        $user_id,
        '%خرید پلن%',
        $thirty_days_ago
    ));
    
    $has_active_plan = false;
    $active_plan_name = '';
    $expire_date = '';
    
    if ($recent_purchase) {
        // استخراج نام پلن از توضیحات
        $desc = $recent_purchase->description;
        if (strpos($desc, 'پایه') !== false) {
            $active_plan_name = 'پایه';
        } elseif (strpos($desc, 'حرفه‌ای') !== false) {
            $active_plan_name = 'حرفه‌ای';
        } elseif (strpos($desc, 'VIP') !== false) {
            $active_plan_name = 'VIP';
        }
        
        $has_active_plan = true;
        $purchase_time = strtotime($recent_purchase->created_at);
        $expire_time = strtotime('+30 days', $purchase_time);
        $expire_date = date_i18n('Y/m/d H:i', $expire_time);
        
        // اگر پلن منقضی شده
        if (time() > $expire_time) {
            $has_active_plan = false;
        }
    }
    
    // اگر فرم ارسال شده - با Redirect جلوگیری از Loop
    if (isset($_POST['var_buy_plan']) && isset($_POST['plan']) && wp_verify_nonce($_POST['var_nonce'], 'var_buy_action')) {
        
        // بررسی محدودیت: اگر کاربر پلن فعال دارد
        if ($has_active_plan) {
            $redirect_url = add_query_arg(array(
                'plan_error' => 'active_plan',
                'plan_name' => urlencode($active_plan_name),
                'expire_date' => urlencode($expire_date)
            ), get_permalink());
            
            wp_redirect($redirect_url);
            exit;
        }
        
        $plan = sanitize_text_field($_POST['plan']);
        $prices = array('basic' => 50000, 'pro' => 150000, 'vip' => 300000);
        
        if (isset($prices[$plan]) && $balance >= $prices[$plan]) {
            $price = $prices[$plan];
            $new_balance = $balance - $price;
            
            // کسر از کیف پول
            $wpdb->update(
                "{$wpdb->prefix}var_wallets",
                array('balance' => $new_balance),
                array('user_id' => $user_id)
            );
            
            // ثبت تراکنش
            $plan_names = array('basic' => 'پایه', 'pro' => 'حرفه‌ای', 'vip' => 'VIP');
            $plan_name = $plan_names[$plan] ?? $plan;
            
            $wpdb->insert("{$wpdb->prefix}var_transactions", array(
                'user_id' => $user_id,
                'amount' => $price,
                'type' => 'debit',
                'description' => 'خرید پلن ' . $plan_name,
                'status' => 'completed',
                'created_at' => current_time('mysql')
            ));
            
            // **REDIRECT برای جلوگیری از Loop**
            $redirect_url = add_query_arg(array(
                'plan_purchased' => 'success',
                'plan_name' => urlencode($plan_name),
                'new_balance' => $new_balance
            ), get_permalink());
            
            wp_redirect($redirect_url);
            exit; // این خط خیلی مهمه!
        }
    }
    
    ob_start();
    
    // نمایش پیام خطا
    if (isset($_GET['plan_error']) && $_GET['plan_error'] == 'active_plan') {
        $plan_name = isset($_GET['plan_name']) ? urldecode($_GET['plan_name']) : '';
        $expire_date = isset($_GET['expire_date']) ? urldecode($_GET['expire_date']) : '';
        
        echo '<div style="background: #fff3cd; color: #856404; padding: 20px; border-radius: 10px; margin: 20px 0; text-align: center; border: 1px solid #ffeaa7;">
            <div style="font-size: 24px; margin-bottom: 10px;">⚠️</div>
            <div style="font-size: 18px; font-weight: bold; margin-bottom: 10px;">شما قبلاً پلن خریداری کرده‌اید!</div>
            <div style="font-size: 16px; margin-bottom: 10px;">پلن فعال شما: <strong>' . esc_html($plan_name) . '</strong></div>
            <div style="font-size: 16px;">تاریخ انقضا: <strong>' . esc_html($expire_date) . '</strong></div>
            <div style="margin-top: 15px; font-size: 14px; color: #856404;">
                <a href="' . esc_url(remove_query_arg(array('plan_error', 'plan_name', 'expire_date'))) . '" style="color: #856404; text-decoration: underline;">
                    بستن این پیام
                </a>
            </div>
        </div>';
    }
    
    // نمایش پیام موفقیت از پارامتر URL
    if (isset($_GET['plan_purchased']) && $_GET['plan_purchased'] == 'success') {
        $plan_name = isset($_GET['plan_name']) ? urldecode($_GET['plan_name']) : '';
        $new_balance = isset($_GET['new_balance']) ? intval($_GET['new_balance']) : 0;
        
        echo '<div style="background: #d4edda; color: #155724; padding: 20px; border-radius: 10px; margin: 20px 0; text-align: center; border: 1px solid #c3e6cb;">
            <div style="font-size: 24px; margin-bottom: 10px;">✅</div>
            <div style="font-size: 18px; font-weight: bold; margin-bottom: 10px;">پلن ' . esc_html($plan_name) . ' با موفقیت خریداری شد!</div>
            <div style="font-size: 16px;">موجودی جدید: ' . number_format($new_balance) . ' تومان</div>
            <div style="margin-top: 10px; font-size: 14px;">پلن شما به مدت ۳۰ روز فعال خواهد بود</div>
            <div style="margin-top: 15px; font-size: 14px; color: #0c5460;">
                <a href="' . esc_url(remove_query_arg(array('plan_purchased', 'plan_name', 'new_balance'))) . '" style="color: #0c5460; text-decoration: underline;">
                    بستن این پیام
                </a>
            </div>
        </div>';
        
        // آپدیت موجودی برای نمایش در صفحه
        $balance = $new_balance;
        $has_active_plan = true;
        $active_plan_name = $plan_name;
        $expire_date = date_i18n('Y/m/d H:i', strtotime('+30 days'));
    }
    ?>
    
    <div style="max-width: 1000px; margin: auto; padding: 20px;">
        <h2 style="text-align: center; color: #333; margin-bottom: 30px;">🎯 خرید پلن ویژه</h2>
        
        <!-- موجودی و وضعیت پلن -->
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 30px;">
            <div style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 20px; border-radius: 10px; text-align: center;">
                <div style="font-size: 14px; opacity: 0.9;">موجودی کیف پول</div>
                <div style="font-size: 32px; font-weight: bold;"><?php echo number_format($balance); ?> تومان</div>
            </div>
            
            <div style="background: <?php echo $has_active_plan ? '#28a745' : '#6c757d'; ?>; color: white; padding: 20px; border-radius: 10px; text-align: center;">
                <div style="font-size: 14px; opacity: 0.9;">وضعیت پلن</div>
                <div style="font-size: 20px; font-weight: bold; margin-top: 5px;">
                    <?php if ($has_active_plan): ?>
                        ✅ <?php echo esc_html($active_plan_name); ?>
                        <div style="font-size: 14px; margin-top: 5px;">انقضا: <?php echo esc_html($expire_date); ?></div>
                    <?php else: ?>
                        رایگان
                        <div style="font-size: 14px; margin-top: 5px;">(بدون پلن فعال)</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        
        <?php if ($has_active_plan): ?>
            <div style="background: #e7f3ff; border: 1px solid #b3d7ff; border-radius: 8px; padding: 20px; margin-bottom: 30px; text-align: center;">
                <div style="font-size: 18px; color: #004085; margin-bottom: 10px;">
                    شما در حال حاضر پلن <strong><?php echo esc_html($active_plan_name); ?></strong> دارید
                </div>
                <div style="color: #004085;">
                    تاریخ انقضا: <strong><?php echo esc_html($expire_date); ?></strong>
                    <br>
                    <small>پس از انقضا می‌توانید مجدداً پلن خریداری کنید</small>
                </div>
            </div>
        <?php endif; ?>
        
        <!-- پلن‌ها -->
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 25px;">
            
            <!-- پلن رایگان -->
            <div style="border: 2px solid #6c757d; border-radius: 12px; overflow: hidden; background: white; opacity: <?php echo $has_active_plan ? '0.7' : '1'; ?>;">
                <div style="background: #6c757d; color: white; padding: 20px; text-align: center;">
                    <h3 style="margin: 0; font-size: 22px;">🆓 رایگان</h3>
                    <div style="font-size: 28px; font-weight: bold; margin-top: 10px;">رایگان</div>
                </div>
                <div style="padding: 25px;">
                    <div style="text-align: right;">
                        <div style="padding: 8px 0; border-bottom: 1px solid #eee;">✅ ۳ ویدیو روزانه</div>
                        <div style="padding: 8px 0; border-bottom: 1px solid #eee;">✅ پاداش استاندارد</div>
                        <div style="padding: 8px 0; border-bottom: 1px solid #eee;">✅ ۱۰٪ پورسانت</div>
                        <div style="padding: 8px 0; color: #dc3545;">❌ ویدیوهای ویژه</div>
                    </div>
                </div>
                <div style="padding: 20px; border-top: 1px solid #eee; text-align: center;">
                    <div style="background: #6c757d; color: white; padding: 12px 30px; border-radius: 6px; width: 100%; font-size: 16px;">
                        <?php echo $has_active_plan ? 'غیرفعال' : 'پلن فعلی'; ?>
                    </div>
                </div>
            </div>
            
            <!-- پلن پایه -->
            <div style="border: 2px solid #007bff; border-radius: 12px; overflow: hidden; background: white; opacity: <?php echo $has_active_plan ? '0.7' : '1'; ?>;">
                <div style="background: #007bff; color: white; padding: 20px; text-align: center;">
                    <h3 style="margin: 0; font-size: 22px;">📊 پایه</h3>
                    <div style="font-size: 28px; font-weight: bold; margin-top: 10px;">۵۰,۰۰۰ تومان</div>
                    <div style="font-size: 14px; opacity: 0.9;">۳۰ روز اعتبار</div>
                </div>
                <div style="padding: 25px;">
                    <div style="text-align: right;">
                        <div style="padding: 8px 0; border-bottom: 1px solid #eee;">✅ ۱۰ ویدیو روزانه</div>
                        <div style="padding: 8px 0; border-bottom: 1px solid #eee;">✅ پاداش استاندارد</div>
                        <div style="padding: 8px 0; border-bottom: 1px solid #eee;">✅ ۱۰٪ پورسانت</div>
                        <div style="padding: 8px 0; color: #28a745;">✅ پشتیبانی اولیه</div>
                    </div>
                </div>
                <div style="padding: 20px; border-top: 1px solid #eee; text-align: center;">
                    <?php if ($has_active_plan): ?>
                        <div style="background: #6c757d; color: white; padding: 12px 30px; border-radius: 6px; width: 100%; font-size: 16px; cursor: not-allowed;">
                            پلن فعال دارید
                        </div>
                    <?php else: ?>
                        <form method="post" style="margin: 0;" onsubmit="return confirm('آیا از خرید پلن پایه به مبلغ ۵۰,۰۰۰ تومان مطمئن هستید؟');">
                            <?php wp_nonce_field('var_buy_action', 'var_nonce'); ?>
                            <input type="hidden" name="var_buy_plan" value="1">
                            <input type="hidden" name="plan" value="basic">
                            <button type="submit" 
                                    style="background: <?php echo $balance >= 50000 ? '#007bff' : '#6c757d'; ?>; 
                                           color: white; padding: 12px 30px; border: none; border-radius: 6px; 
                                           width: 100%; font-size: 16px; cursor: <?php echo $balance >= 50000 ? 'pointer' : 'not-allowed'; ?>;"
                                    <?php echo $balance < 50000 ? 'disabled' : ''; ?>>
                                <?php echo $balance >= 50000 ? 'خرید از کیف پول' : 'موجودی ناکافی'; ?>
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
            
            <!-- پلن حرفه‌ای -->
            <div style="border: 2px solid #6f42c1; border-radius: 12px; overflow: hidden; background: white; opacity: <?php echo $has_active_plan ? '0.7' : '1'; ?>;">
                <div style="background: #6f42c1; color: white; padding: 20px; text-align: center;">
                    <h3 style="margin: 0; font-size: 22px;">⚡ حرفه‌ای</h3>
                    <div style="font-size: 28px; font-weight: bold; margin-top: 10px;">۱۵۰,۰۰۰ تومان</div>
                    <div style="font-size: 14px; opacity: 0.9;">۳۰ روز اعتبار</div>
                </div>
                <div style="padding: 25px;">
                    <div style="text-align: right;">
                        <div style="padding: 8px 0; border-bottom: 1px solid #eee;">✅ حداقل ویدیو روزانه 5</div>
                        <div style="padding: 8px 0; border-bottom: 1px solid #eee;">✅ تعداد زیرمجموعه رهنی 100</div>
                        <div style="padding: 8px 0; border-bottom: 1px solid #eee;">✅ نوع زیرمجموعه ها بسیار فعال</div>
                        <div style="padding: 8px 0; color: #28a745;">✅ ویدیوهای ویژه</div>
                    </div>
                </div>
                <div style="padding: 20px; border-top: 1px solid #eee; text-align: center;">
                    <?php if ($has_active_plan): ?>
                        <div style="background: #6c757d; color: white; padding: 12px 30px; border-radius: 6px; width: 100%; font-size: 16px; cursor: not-allowed;">
                            پلن فعال دارید
                        </div>
                    <?php else: ?>
                        <form method="post" style="margin: 0;" onsubmit="return confirm('آیا از خرید پلن حرفه‌ای به مبلغ ۱۵۰,۰۰۰ تومان مطمئن هستید؟');">
                            <?php wp_nonce_field('var_buy_action', 'var_nonce'); ?>
                            <input type="hidden" name="var_buy_plan" value="1">
                            <input type="hidden" name="plan" value="pro">
                            <button type="submit" 
                                    style="background: <?php echo $balance >= 150000 ? '#6f42c1' : '#6c757d'; ?>; 
                                           color: white; padding: 12px 30px; border: none; border-radius: 6px; 
                                           width: 100%; font-size: 16px; cursor: <?php echo $balance >= 150000 ? 'pointer' : 'not-allowed'; ?>;"
                                    <?php echo $balance < 150000 ? 'disabled' : ''; ?>>
                                <?php echo $balance >= 150000 ? 'خرید از کیف پول' : 'موجودی ناکافی'; ?>
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
            
        </div>
        
        <!-- اطلاعات -->
        <div style="background: #f8f9fa; border-radius: 10px; padding: 20px; margin-top: 30px; text-align: center; color: #666;">
            <p style="margin: 0;">💰 هر کاربر می‌تواند هر ۳۰ روز یکبار پلن خریداری کند</p>
            <p style="margin: 10px 0 0 0;">⏰ پلن فعلی باید منقضی شود تا امکان خرید مجدد فراهم شود</p>
        </div>
    </div>
    
    <?php
    return ob_get_clean();
}

/**
 * تابع کمکی برای دریافت موجودی کیف پول
 */
private function get_user_wallet_balance($user_id) {
    global $wpdb;
    
    $wallet = $wpdb->get_row($wpdb->prepare(
        "SELECT balance FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
        $user_id
    ));
    
    return $wallet ? floatval($wallet->balance) : 0;
}
/**
 * صفحه ادمین برای مدیریت پلن‌ها
 */
/**
 * صفحه ادمین برای مدیریت پلن‌های کاربران
 */
public function admin_plans() {
    global $wpdb;
    
    // دیباگ - لاگ کردن درخواست
    error_log("🔄 admin_plans() فراخوانی شد");
    
    $current_page = isset($_GET['paged']) ? intval($_GET['paged']) : 1;
    $per_page = 20;
    $offset = ($current_page - 1) * $per_page;
    
    // ساخت شرط WHERE
    $where_clauses = array('1=1');
    $where_params = array();
    
    $user_id = isset($_GET['user_id']) ? intval($_GET['user_id']) : 0;
    $plan_id = isset($_GET['plan_id']) ? sanitize_text_field($_GET['plan_id']) : '';
    $status_filter = isset($_GET['status']) ? sanitize_text_field($_GET['status']) : '';
    $search = isset($_GET['search']) ? sanitize_text_field($_GET['search']) : '';
    
    if ($user_id > 0) {
        $where_clauses[] = 'up.user_id = %d';
        $where_params[] = $user_id;
    }
    
    if ($plan_id && $plan_id != 'all') {
        $where_clauses[] = 'up.plan_id = %s';
        $where_params[] = $plan_id;
    }
    
    if ($search) {
        $where_clauses[] = '(u.user_login LIKE %s OR u.display_name LIKE %s OR u.user_email LIKE %s)';
        $search_term = '%' . $wpdb->esc_like($search) . '%';
        $where_params[] = $search_term;
        $where_params[] = $search_term;
        $where_params[] = $search_term;
    }
    
    // فیلتر وضعیت با منطق صحیح
    if ($status_filter === 'active') {
        $where_clauses[] = 'up.status = %s';
        $where_clauses[] = 'up.expire_date > NOW()';
        $where_params[] = 'active';
    } elseif ($status_filter === 'expired') {
        $where_clauses[] = 'up.status = %s';
        $where_clauses[] = 'up.expire_date <= NOW()';
        $where_params[] = 'active';
    } elseif ($status_filter === 'cancelled') {
        $where_clauses[] = 'up.status = %s';
        $where_params[] = 'cancelled';
    } elseif ($status_filter === 'all_active') {
        $where_clauses[] = 'up.status = %s';
        $where_params[] = 'active';
    }
    
    $where = 'WHERE ' . implode(' AND ', $where_clauses);
    
    // شمارش کل رکوردها
    $count_query = "SELECT COUNT(*) FROM {$wpdb->prefix}var_user_plans up
                    LEFT JOIN {$wpdb->users} u ON up.user_id = u.ID
                    $where";
    
    if (!empty($where_params)) {
        $count_query = $wpdb->prepare($count_query, $where_params);
    }
    
    error_log("🔍 Count Query: " . $count_query);
    error_log("📋 Where Params: " . print_r($where_params, true));
    
    $total_plans = $wpdb->get_var($count_query);
    $total_pages = ceil($total_plans / $per_page);
    
    error_log("📊 Total Plans in DB: " . $total_plans);
    
    // دریافت لیست پلن‌ها
    $query = "SELECT up.*, 
                     u.user_login, 
                     u.display_name,
                     u.user_email,
                     u.user_registered
              FROM {$wpdb->prefix}var_user_plans up
              LEFT JOIN {$wpdb->users} u ON up.user_id = u.ID
              $where
              ORDER BY up.created_at DESC
              LIMIT %d, %d";
    
    $where_params[] = $offset;
    $where_params[] = $per_page;
    
    if (!empty($where_params)) {
        $query = $wpdb->prepare($query, $where_params);
    }
    
    error_log("🔍 Main Query: " . $query);
    
    $plans = $wpdb->get_results($query);
    
    // دیباگ: نمایش داده‌های یافت شده
    error_log("📊 Plans found: " . count($plans));
    if ($plans && count($plans) > 0) {
        foreach ($plans as $plan) {
            error_log("📋 Plan ID: {$plan->id}, User: {$plan->user_id} ({$plan->user_login}), Plan: {$plan->plan_id}, Status: {$plan->status}, Expire: {$plan->expire_date}");
        }
    } else {
        error_log("⚠️ هیچ پلنی یافت نشد. بررسی کنید:");
        error_log("1. آیا جدول var_user_plans وجود دارد؟");
        error_log("2. آیا کاربران پلن خریده‌اند؟");
        error_log("3. کوئری صحیح است؟");
    }
    
    // آمار کلی
    $stats = array(
        'total' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_user_plans") ?: 0,
        'active' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_user_plans WHERE status = 'active' AND expire_date > NOW()") ?: 0,
        'expired' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_user_plans WHERE status = 'active' AND expire_date <= NOW()") ?: 0,
        'cancelled' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}var_user_plans WHERE status = 'cancelled'") ?: 0,
        'total_revenue' => $wpdb->get_var("SELECT SUM(price) FROM {$wpdb->prefix}var_user_plans WHERE status != 'cancelled'") ?: 0,
        'total_refunds' => $wpdb->get_var("SELECT SUM(refund_amount) FROM {$wpdb->prefix}var_user_plans WHERE status = 'cancelled'") ?: 0,
    );
    
    error_log("📈 Stats: " . print_r($stats, true));
    
    ?>
    <div class="wrap">
        <h1><?php _e('مدیریت پلن‌های کاربران', 'video-ads-rewards'); ?></h1>
        
        <!-- نمایش اطلاعات دیباگ -->
        <div class="notice notice-info">
            <p><strong>اطلاعات سیستم:</strong></p>
            <p>تعداد کل پلن‌ها در دیتابیس: <strong><?php echo $stats['total']; ?></strong></p>
            <p>پلن‌های فعال: <strong><?php echo $stats['active']; ?></strong></p>
            <p>پلن‌های منقضی شده: <strong><?php echo $stats['expired']; ?></strong></p>
            <p>پلن‌های لغو شده: <strong><?php echo $stats['cancelled']; ?></strong></p>
            <p>درآمد کل: <strong><?php echo number_format($stats['total_revenue']); ?> تومان</strong></p>
            <p>عودت کل: <strong><?php echo number_format($stats['total_refunds']); ?> تومان</strong></p>
        </div>
        
        <div class="var-stats-cards">
            <div class="var-stat-card">
                <h3><?php echo number_format($stats['total']); ?></h3>
                <p><?php _e('کل پلن‌ها', 'video-ads-rewards'); ?></p>
            </div>
            
            <div class="var-stat-card">
                <h3><?php echo number_format($stats['active']); ?></h3>
                <p><?php _e('پلن‌های فعال', 'video-ads-rewards'); ?></p>
            </div>
            
            <div class="var-stat-card">
                <h3><?php echo number_format($stats['expired']); ?></h3>
                <p><?php _e('منقضی شده', 'video-ads-rewards'); ?></p>
            </div>
            
            <div class="var-stat-card">
                <h3><?php echo number_format($stats['cancelled']); ?></h3>
                <p><?php _e('لغو شده', 'video-ads-rewards'); ?></p>
            </div>
            
            <div class="var-stat-card">
                <h3><?php echo number_format($stats['total_revenue']); ?></h3>
                <p><?php _e('درآمد کل', 'video-ads-rewards'); ?></p>
            </div>
            
            <div class="var-stat-card">
                <h3><?php echo number_format($stats['total_refunds']); ?></h3>
                <p><?php _e('عودت کل', 'video-ads-rewards'); ?></p>
            </div>
        </div>
        
        <div class="var-admin-section">
            <div class="var-filters">
                <form method="get" action="<?php echo admin_url('admin.php'); ?>">
                    <input type="hidden" name="page" value="var-plans">
                    
                    <div class="var-filter-row">
                        <div class="var-filter-group">
                            <label><?php _e('وضعیت:', 'video-ads-rewards'); ?></label>
                            <select name="status">
                                <option value=""><?php _e('همه وضعیت‌ها', 'video-ads-rewards'); ?></option>
                                <option value="active" <?php selected($status_filter == 'active'); ?>>
                                    <?php _e('فعال (منقضی نشده)', 'video-ads-rewards'); ?>
                                </option>
                                <option value="all_active" <?php selected($status_filter == 'all_active'); ?>>
                                    <?php _e('همه فعال‌ها', 'video-ads-rewards'); ?>
                                </option>
                                <option value="expired" <?php selected($status_filter == 'expired'); ?>>
                                    <?php _e('منقضی شده', 'video-ads-rewards'); ?>
                                </option>
                                <option value="cancelled" <?php selected($status_filter == 'cancelled'); ?>>
                                    <?php _e('لغو شده', 'video-ads-rewards'); ?>
                                </option>
                            </select>
                        </div>
                        
                        <div class="var-filter-group">
                            <label><?php _e('نوع پلن:', 'video-ads-rewards'); ?></label>
                            <select name="plan_id">
                                <option value="all"><?php _e('همه پلن‌ها', 'video-ads-rewards'); ?></option>
                                <?php foreach ($this->plans as $plan_key => $plan_data): ?>
                                    <option value="<?php echo esc_attr($plan_key); ?>" <?php selected($plan_id == $plan_key); ?>>
                                        <?php echo esc_html($plan_data['name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="var-filter-group">
                            <label><?php _e('شناسه کاربر:', 'video-ads-rewards'); ?></label>
                            <input type="number" name="user_id" placeholder="ID کاربر" value="<?php echo esc_attr($user_id); ?>">
                        </div>
                        
                        <div class="var-filter-group">
                            <label><?php _e('جستجو:', 'video-ads-rewards'); ?></label>
                            <input type="text" name="search" placeholder="نام کاربر، ایمیل..." value="<?php echo esc_attr($search); ?>">
                        </div>
                        
                        <div class="var-filter-group">
                            <button type="submit" class="button button-primary"><?php _e('اعمال فیلتر', 'video-ads-rewards'); ?></button>
                            <a href="<?php echo admin_url('admin.php?page=var-plans'); ?>" class="button">
                                <?php _e('حذف فیلترها', 'video-ads-rewards'); ?>
                            </a>
                        </div>
                    </div>
                </form>
            </div>
            
            <div class="var-admin-card">
                <?php if ($total_plans > 0): ?>
                    <p class="var-results-count">نمایش <strong><?php echo count($plans); ?></strong> از <strong><?php echo $total_plans; ?></strong> پلن</p>
                <?php endif; ?>
                
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th><?php _e('ID', 'video-ads-rewards'); ?></th>
                            <th><?php _e('کاربر', 'video-ads-rewards'); ?></th>
                            <th><?php _e('پلن', 'video-ads-rewards'); ?></th>
                            <th><?php _e('قیمت', 'video-ads-rewards'); ?></th>
                            <th><?php _e('تاریخ خرید', 'video-ads-rewards'); ?></th>
                            <th><?php _e('تاریخ انقضا', 'video-ads-rewards'); ?></th>
                            <th><?php _e('روزهای باقی‌مانده', 'video-ads-rewards'); ?></th>
                            <th><?php _e('روش پرداخت', 'video-ads-rewards'); ?></th>
                            <th><?php _e('وضعیت', 'video-ads-rewards'); ?></th>
                            <th><?php _e('عودت', 'video-ads-rewards'); ?></th>
                            <th><?php _e('عملیات', 'video-ads-rewards'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($plans && count($plans) > 0): ?>
                            <?php foreach ($plans as $plan): ?>
                                <?php
                                $current_time = current_time('timestamp');
                                $expire_time = strtotime($plan->expire_date);
                                $is_expired = $expire_time < $current_time;
                                $plan_name = $this->plans[$plan->plan_id]['name'] ?? $plan->plan_id;
                                $status = $plan->status;
                                
                                // اگر وضعیت active است اما تاریخ انقضا گذشته، آن را expired نشان بده
                                if ($status == 'active' && $is_expired) {
                                    $display_status = 'expired';
                                } else {
                                    $display_status = $status;
                                }
                                
                                // محاسبه روزهای باقی‌مانده
                                $days_remaining = 0;
                                if (!$is_expired && $status == 'active') {
                                    $days_remaining = floor(($expire_time - $current_time) / (60 * 60 * 24));
                                }
                                ?>
                                <tr>
                                    <td><?php echo $plan->id; ?></td>
                                    <td>
                                        <a href="<?php echo admin_url('user-edit.php?user_id=' . $plan->user_id); ?>" target="_blank">
                                            <strong><?php echo esc_html($plan->display_name ?: $plan->user_login); ?></strong>
                                        </a>
                                        <br>
                                        <small><?php echo esc_html($plan->user_email); ?></small>
                                        <br>
                                        <small>ID: <?php echo $plan->user_id; ?></small>
                                        <?php if ($plan->user_registered): ?>
                                            <br>
                                            <small>عضویت: <?php echo date_i18n('Y/m/d', strtotime($plan->user_registered)); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <strong><?php echo esc_html($plan_name); ?></strong>
                                        <br>
                                        <small><?php echo $plan->plan_id; ?></small>
                                    </td>
                                    <td><?php echo number_format($plan->price); ?> <?php _e('تومان', 'video-ads-rewards'); ?></td>
                                    <td><?php echo date_i18n('Y/m/d H:i', strtotime($plan->purchase_date)); ?></td>
                                    <td>
                                        <?php echo date_i18n('Y/m/d H:i', strtotime($plan->expire_date)); ?>
                                        <?php if ($is_expired && $plan->status == 'active'): ?>
                                            <br>
                                            <small class="var-expired-badge"><?php _e('منقضی شده', 'video-ads-rewards'); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($display_status == 'active' && $days_remaining > 0): ?>
                                            <span class="var-days-remaining">
                                                <?php echo $days_remaining; ?> روز
                                            </span>
                                        <?php elseif ($display_status == 'expired'): ?>
                                            <span class="var-expired"><?php _e('منقضی', 'video-ads-rewards'); ?></span>
                                        <?php elseif ($display_status == 'cancelled'): ?>
                                            <span class="var-cancelled"><?php _e('لغو شده', 'video-ads-rewards'); ?></span>
                                        <?php else: ?>
                                            <span class="var-no-days">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo esc_html($plan->payment_method); ?></td>
                                    <td>
                                        <span class="var-status-badge var-status-<?php echo $display_status; ?>">
                                            <?php 
                                            $status_labels = array(
                                                'active' => __('فعال', 'video-ads-rewards'),
                                                'expired' => __('منقضی', 'video-ads-rewards'),
                                                'cancelled' => __('لغو شده', 'video-ads-rewards')
                                            );
                                            echo $status_labels[$display_status] ?? $display_status;
                                            ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($plan->status == 'cancelled' && $plan->refund_amount > 0): ?>
                                            <span class="var-refund-amount">
                                                <?php echo number_format($plan->refund_amount); ?> تومان
                                            </span>
                                            <?php if ($plan->cancelled_at): ?>
                                                <br>
                                                <small><?php echo date_i18n('Y/m/d', strtotime($plan->cancelled_at)); ?></small>
                                            <?php endif; ?>
                                            <?php if ($plan->cancellation_reason): ?>
                                                <br>
                                                <small title="<?php echo esc_attr($plan->cancellation_reason); ?>">
                                                    <?php echo mb_strimwidth(esc_html($plan->cancellation_reason), 0, 30, '...'); ?>
                                                </small>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="var-no-refund">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($plan->status == 'active' && !$is_expired): ?>
                                            <button class="button button-small var-cancel-plan-btn" 
                                                    data-plan-id="<?php echo $plan->id; ?>"
                                                    data-user-id="<?php echo $plan->user_id; ?>"
                                                    data-user-name="<?php echo esc_attr($plan->display_name ?: $plan->user_login); ?>"
                                                    data-plan-name="<?php echo esc_attr($plan_name); ?>"
                                                    data-plan-price="<?php echo $plan->price; ?>"
                                                    data-plan-status="<?php echo $plan->status; ?>">
                                                <?php _e('لغو و عودت وجه', 'video-ads-rewards'); ?>
                                            </button>
                                        <?php elseif ($plan->status == 'cancelled'): ?>
                                            <small><?php _e('لغو شده', 'video-ads-rewards'); ?></small>
                                            <?php if ($plan->cancelled_at): ?>
                                                <br>
                                                <small><?php echo date_i18n('Y/m/d', strtotime($plan->cancelled_at)); ?></small>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <small><?php _e('غیرقابل لغو', 'video-ads-rewards'); ?></small>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="11" class="var-no-data">
                                    <?php if ($user_id > 0 || $plan_id || $status_filter || $search): ?>
                                        <?php _e('هیچ پلنی با فیلترهای اعمال شده یافت نشد.', 'video-ads-rewards'); ?>
                                        <br>
                                        <a href="<?php echo admin_url('admin.php?page=var-plans'); ?>" class="button button-small">
                                            <?php _e('حذف فیلترها', 'video-ads-rewards'); ?>
                                        </a>
                                    <?php else: ?>
                                        <div class="var-empty-state">
                                            <h3><?php _e('هنوز هیچ پلنی ثبت نشده است.', 'video-ads-rewards'); ?></h3>
                                            <p><?php _e('کاربران می‌توانند از طریق صفحه پلن‌ها اقدام به خرید کنند.', 'video-ads-rewards'); ?></p>
                                            <p><?php _e('اطلاعات دیباگ در فایل error_log ذخیره شده است.', 'video-ads-rewards'); ?></p>
                                            <?php
                                            // بررسی وجود جدول
                                            $table_name = $wpdb->prefix . 'var_user_plans';
                                            $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$table_name'") == $table_name;
                                            ?>
                                            <p>وضعیت جدول: <strong><?php echo $table_exists ? '✅ وجود دارد' : '❌ وجود ندارد'; ?></strong></p>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
                
                <?php if ($total_pages > 1): ?>
                    <div class="var-pagination">
                        <?php
                        echo paginate_links(array(
                            'base' => add_query_arg('paged', '%#%'),
                            'format' => '',
                            'prev_text' => __('&laquo; قبلی', 'video-ads-rewards'),
                            'next_text' => __('بعدی &raquo;', 'video-ads-rewards'),
                            'total' => $total_pages,
                            'current' => $current_page
                        ));
                        ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <!-- مدال لغو پلن -->
    <div id="var-cancel-plan-modal" style="display:none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 9999; display: flex; align-items: center; justify-content: center;">
        <div class="var-modal-content" style="background: white; padding: 30px; border-radius: 8px; max-width: 500px; width: 90%; max-height: 80vh; overflow-y: auto;">
            <h3 id="var-cancel-plan-title">لغو پلن و عودت وجه</h3>
            <form id="var-cancel-plan-form">
                <input type="hidden" id="var-cancel-plan-id" name="plan_id" value="">
                <input type="hidden" id="var-cancel-user-id" name="user_id" value="">
                
                <div class="var-form-group" style="margin-bottom: 15px;">
                    <label for="var-original-price" style="display: block; margin-bottom: 5px; font-weight: bold;">مبلغ اصلی پلن (تومان)</label>
                    <input type="text" id="var-original-price" readonly class="regular-text" style="width: 100%; padding: 8px;">
                </div>
                
                <div class="var-form-group" style="margin-bottom: 15px;">
                    <label for="var-refund-amount" style="display: block; margin-bottom: 5px; font-weight: bold;">مبلغ عودت به کیف پول (تومان) *</label>
                    <input type="number" id="var-refund-amount" name="refund_amount" min="0" step="1000" required class="regular-text" style="width: 100%; padding: 8px;">
                    <small style="color: #666; font-size: 12px;">مبلغی که می‌خواهید به کیف پول کاربر واریز کنید (حداکثر: <span id="var-max-refund">0</span> تومان)</small>
                </div>
                
                <div class="var-form-group" style="margin-bottom: 15px;">
                    <label for="var-cancel-reason" style="display: block; margin-bottom: 5px; font-weight: bold;">دلیل لغو</label>
                    <textarea id="var-cancel-reason" name="reason" rows="3" class="large-text" style="width: 100%; padding: 8px;" placeholder="دلیل لغو کردن پلن را وارد کنید..."></textarea>
                </div>
                
                <div class="var-form-actions" style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" class="button button-primary">تایید لغو و عودت وجه</button>
                    <button type="button" class="button var-modal-cancel-btn">انصراف</button>
                </div>
            </form>
            <div id="var-cancel-message" style="margin-top: 15px;"></div>
        </div>
    </div>
    
    <style>
    .var-stats-cards {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 15px;
        margin: 30px 0;
    }
    
    .var-stat-card {
        background: white;
        border-radius: 8px;
        padding: 20px;
        text-align: center;
        box-shadow: 0 2px 10px rgba(0,0,0,0.1);
    }
    
    .var-stat-card h3 {
        font-size: 24px;
        color: #0073aa;
        margin: 0 0 10px 0;
    }
    
    .var-stat-card p {
        color: #666;
        margin: 0;
        font-size: 14px;
    }
    
    .var-results-count {
        background: #f8f9fa;
        padding: 10px 15px;
        border-radius: 6px;
        margin-bottom: 15px;
        border-right: 4px solid #0073aa;
    }
    
    .var-expired-badge {
        background: #ffc107;
        color: #856404;
        padding: 2px 6px;
        border-radius: 3px;
        font-size: 11px;
        font-weight: bold;
        display: inline-block;
        margin-top: 5px;
    }
    
    .var-status-badge {
        padding: 4px 8px;
        border-radius: 4px;
        font-size: 12px;
        font-weight: bold;
        display: inline-block;
    }
    
    .var-status-active {
        background: #d4edda;
        color: #155724;
    }
    
    .var-status-expired {
        background: #fff3cd;
        color: #856404;
    }
    
    .var-status-cancelled {
        background: #f8d7da;
        color: #721c24;
    }
    
    .var-days-remaining {
        color: #28a745;
        font-weight: bold;
    }
    
    .var-expired {
        color: #dc3545;
        font-weight: bold;
    }
    
    .var-cancelled {
        color: #6c757d;
        font-weight: bold;
    }
    
    .var-no-days {
        color: #6c757d;
        font-style: italic;
    }
    
    .var-refund-amount {
        color: #28a745;
        font-weight: bold;
        display: block;
    }
    
    .var-no-refund {
        color: #6c757d;
        font-style: italic;
    }
    
    .var-empty-state {
        text-align: center;
        padding: 40px 20px;
    }
    
    .var-empty-state h3 {
        color: #6c757d;
        margin-bottom: 15px;
    }
    
    .var-empty-state p {
        color: #6c757d;
        margin-bottom: 10px;
    }
    
    .var-cancel-plan-btn {
        background: #dc3545;
        color: white;
        border-color: #dc3545;
    }
    
    .var-cancel-plan-btn:hover {
        background: #c82333;
        border-color: #bd2130;
    }
    
    .var-no-data {
        text-align: center;
        padding: 40px !important;
    }
    
    .var-filter-row {
        display: flex;
        flex-wrap: wrap;
        gap: 15px;
        align-items: flex-end;
    }
    
    .var-filter-group {
        display: flex;
        flex-direction: column;
        gap: 5px;
    }
    
    .var-filter-group label {
        font-weight: 600;
        font-size: 13px;
    }
    
    .var-filter-group select,
    .var-filter-group input {
        min-width: 150px;
        padding: 6px 10px;
    }
    
    .var-filters {
        background: white;
        padding: 20px;
        margin: 20px 0;
        border-radius: 8px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.1);
    }
    </style>
    
    <script>
    jQuery(document).ready(function($) {
        // باز کردن مدال لغو پلن
        $(document).on('click', '.var-cancel-plan-btn', function() {
            var planId = $(this).data('plan-id');
            var userId = $(this).data('user-id');
            var userName = $(this).data('user-name');
            var planName = $(this).data('plan-name');
            var planPrice = $(this).data('plan-price');
            var planStatus = $(this).data('plan-status');
            
            // اگر پلن قبلاً لغو شده باشد
            if (planStatus === 'cancelled') {
                alert('این پلن قبلاً لغو شده است.');
                return;
            }
            
            // تنظیم مقادیر فرم
            $('#var-cancel-plan-id').val(planId);
            $('#var-cancel-user-id').val(userId);
            $('#var-original-price').val(planPrice.toLocaleString() + ' تومان');
            $('#var-refund-amount').val(planPrice);
            $('#var-refund-amount').attr('max', planPrice);
            $('#var-max-refund').text(planPrice.toLocaleString());
            $('#var-cancel-reason').val('');
            $('#var-cancel-plan-title').text('لغو پلن: ' + planName + ' - کاربر: ' + userName);
            
            // نمایش مدال
            $('#var-cancel-plan-modal').show();
            $('#var-cancel-message').html('');
        });
        
        // بستن مدال
        $('.var-modal-cancel-btn').on('click', function() {
            $('#var-cancel-plan-modal').hide();
        });
        
        $(document).on('click', function(e) {
            if ($(e.target).attr('id') === 'var-cancel-plan-modal') {
                $('#var-cancel-plan-modal').hide();
            }
        });
        
        // ارسال فرم لغو پلن
        $('#var-cancel-plan-form').on('submit', function(e) {
            e.preventDefault();
            
            var form = $(this);
            var formData = $(this).serialize();
            formData += '&action=var_cancel_user_plan&nonce=' + var_admin_ajax.nonce;
            
            var submitBtn = form.find('button[type="submit"]');
            var originalText = submitBtn.text();
            
            submitBtn.prop('disabled', true).text('در حال پردازش...');
            $('#var-cancel-message').html('');
            
            // اعتبارسنجی
            var refundAmount = parseFloat($('#var-refund-amount').val());
            var maxRefund = parseFloat($('#var-refund-amount').attr('max'));
            
            if (isNaN(refundAmount) || refundAmount < 0) {
                alert('مبلغ عودت نامعتبر است.');
                submitBtn.prop('disabled', false).text(originalText);
                return;
            }
            
            if (refundAmount > maxRefund) {
                alert('مبلغ عودت نمی‌تواند بیشتر از مبلغ اصلی پلن باشد.');
                submitBtn.prop('disabled', false).text(originalText);
                return;
            }
            
            var confirmMsg = 'آیا مطمئن هستید که می‌خواهید این پلن را لغو کنید؟\n';
            if (refundAmount > 0) {
                confirmMsg += 'مبلغ ' + refundAmount.toLocaleString() + ' تومان به کیف پول کاربر واریز خواهد شد.';
            } else {
                confirmMsg += 'بدون عودت وجه.';
            }
            
            if (!confirm(confirmMsg)) {
                submitBtn.prop('disabled', false).text(originalText);
                return;
            }
            
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: formData,
                success: function(response) {
                    if (response.success) {
                        $('#var-cancel-message').html(
                            '<div class="notice notice-success"><p>' + response.data.message + '</p></div>'
                        );
                        
                        setTimeout(function() {
                            $('#var-cancel-plan-modal').hide();
                            location.reload();
                        }, 2000);
                    } else {
                        $('#var-cancel-message').html(
                            '<div class="notice notice-error"><p>' + response.data.message + '</p></div>'
                        );
                        submitBtn.prop('disabled', false).text(originalText);
                    }
                },
                error: function() {
                    $('#var-cancel-message').html(
                        '<div class="notice notice-error"><p>خطا در ارتباط با سرور</p></div>'
                    );
                    submitBtn.prop('disabled', false).text(originalText);
                }
            });
        });
    });
    </script>
    <?php
}
// ==================== سیستم لغو و عودت وجه پلن ====================

/**
 * لغو پلن و عودت وجه به کاربر
 */
public function cancel_user_plan($plan_record_id, $cancellation_reason = '') {
    global $wpdb;
    
    // دریافت اطلاعات پلن
    $plan_record = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_user_plans WHERE id = %d",
        $plan_record_id
    ));
    
    if (!$plan_record) {
        return array('success' => false, 'message' => 'رکورد پلن یافت نشد.');
    }
    
    // بررسی اینکه پلن قبلاً لغو نشده باشد
    if ($plan_record->status == 'cancelled') {
        return array('success' => false, 'message' => 'این پلن قبلاً لغو شده است.');
    }
    
    // بررسی تاریخ انقضا
    if (strtotime($plan_record->expire_date) < current_time('timestamp')) {
        return array('success' => false, 'message' => 'پلن منقضی شده است و قابل لغو نیست.');
    }
    
    // محاسبه مبلغ قابل عودت (بر اساس تعداد روزهای باقی‌مانده)
    $purchase_date = strtotime($plan_record->purchase_date);
    $expire_date = strtotime($plan_record->expire_date);
    $current_date = current_time('timestamp');
    
    // اگر تاریخ جاری بعد از تاریخ انقضا باشد
    if ($current_date > $expire_date) {
        return array('success' => false, 'message' => 'پلن منقضی شده و قابل عودت نیست.');
    }
    
    // محاسبه درصد باقی‌مانده
    $total_days = ($expire_date - $purchase_date) / (60 * 60 * 24);
    $remaining_days = ($expire_date - $current_date) / (60 * 60 * 24);
    
    if ($total_days <= 0) {
        $refund_percentage = 0;
    } else {
        $refund_percentage = ($remaining_days / $total_days) * 100;
    }
    
    // حداقل و حداکثر درصد عودت
    $min_refund_percentage = 50; // حداقل 50% عودت
    $refund_percentage = max($min_refund_percentage, $refund_percentage);
    
    // محاسبه مبلغ عودت
    $refund_amount = ($plan_record->price * $refund_percentage) / 100;
    
    // 1. عودت وجه به کیف پول کاربر
    $wallet = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
        $plan_record->user_id
    ));
    
    if ($wallet) {
        $new_balance = floatval($wallet->balance) + $refund_amount;
        
        $wpdb->update(
            "{$wpdb->prefix}var_wallets",
            array(
                'balance' => $new_balance,
                'last_updated' => current_time('mysql')
            ),
            array('user_id' => $plan_record->user_id)
        );
    } else {
        // ایجاد کیف پول اگر وجود ندارد
        $wpdb->insert("{$wpdb->prefix}var_wallets", array(
            'user_id' => $plan_record->user_id,
            'balance' => $refund_amount,
            'last_updated' => current_time('mysql')
        ));
    }
    
    // 2. ثبت تراکنش عودت
    $wpdb->insert("{$wpdb->prefix}var_transactions", array(
        'user_id' => $plan_record->user_id,
        'amount' => $refund_amount,
        'type' => 'credit',
        'description' => sprintf('عودت وجه پلن %s (لغو توسط ادمین) - %s', 
            $this->plans[$plan_record->plan_id]['name'] ?? $plan_record->plan_id,
            $cancellation_reason
        ),
        'status' => 'completed',
        'created_at' => current_time('mysql')
    ));
    
    // 3. به‌روزرسانی وضعیت پلن
    $wpdb->update(
        "{$wpdb->prefix}var_user_plans",
        array(
            'status' => 'cancelled',
            'cancelled_at' => current_time('mysql'),
            'refund_amount' => $refund_amount,
            'cancellation_reason' => $cancellation_reason,
            'updated_at' => current_time('mysql')
        ),
        array('id' => $plan_record_id)
    );
    
    // 4. ارسال ایمیل به کاربر
    $this->send_plan_cancellation_email($plan_record->user_id, $plan_record_id, $refund_amount, $cancellation_reason);
    
    return array(
        'success' => true,
        'message' => sprintf(
            'پلن با موفقیت لغو شد و مبلغ %s تومان به کیف پول کاربر عودت داده شد.',
            number_format($refund_amount)
        ),
        'refund_amount' => $refund_amount,
        'refund_percentage' => round($refund_percentage, 2)
    );
}

/**
 * ارسال ایمیل لغو پلن
 */
private function send_plan_cancellation_email($user_id, $plan_record_id, $refund_amount, $reason = '') {
    global $wpdb;
    
    $user = get_user_by('id', $user_id);
    if (!$user) return;
    
    $plan_record = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_user_plans WHERE id = %d",
        $plan_record_id
    ));
    
    $plan_name = $this->plans[$plan_record->plan_id]['name'] ?? $plan_record->plan_id;
    
    $subject = sprintf('لغو پلن %s - %s', $plan_name, get_bloginfo('name'));
    $message = sprintf(__(
        "سلام %s،\n\n"
        . "پلن %s شما با موفقیت لغو شد.\n\n"
        . "مشخصات لغو:\n"
        . "• نام پلن: %s\n"
        . "• مبلغ عودت: %s تومان\n"
        . "• تاریخ لغو: %s\n"
        . "• دلیل لغو: %s\n\n"
        . "مبلغ عودت به کیف پول شما اضافه شده است.\n\n"
        . "با تشکر\n"
        . "%s"
        , 'video-ads-rewards'),
        $user->display_name,
        $plan_name,
        $plan_name,
        number_format($refund_amount),
        date_i18n('Y/m/d H:i'),
        $reason ?: 'بدون دلیل',
        get_bloginfo('name')
    );
    
    wp_mail($user->user_email, $subject, $message);
}

/**
 * Ajax action برای لغو پلن
 */
public function ajax_cancel_user_plan() {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => __('شما مجوز انجام این کار را ندارید.', 'video-ads-rewards')));
    }
    
    if (!wp_verify_nonce($_POST['nonce'], 'var_admin_nonce')) {
        wp_send_json_error(array('message' => __('خطای امنیتی.', 'video-ads-rewards')));
    }
    
    $plan_id = intval($_POST['plan_id']);
    $user_id = intval($_POST['user_id']);
    
    // دریافت مبلغ عودت و دلیل از فرم (اگر ارسال شده باشد)
    $refund_amount = isset($_POST['refund_amount']) ? floatval($_POST['refund_amount']) : 0;
    $reason = isset($_POST['reason']) ? sanitize_textarea_field($_POST['reason']) : 'کنسل توسط ادمین';
    
    global $wpdb;
    
    error_log("🔄 شروع کنسل کردن پلن توسط ادمین");
    error_log("📋 Plan ID: $plan_id, User ID: $user_id");
    error_log("💰 مبلغ عودت درخواستی: $refund_amount");
    
    // بررسی وجود پلن
    $plan = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_user_plans WHERE id = %d",
        $plan_id
    ));
    
    if (!$plan) {
        wp_send_json_error(array('message' => __('پلن مورد نظر یافت نشد.', 'video-ads-rewards')));
    }
    
    // بررسی وضعیت پلن
    if ($plan->status != 'active') {
        wp_send_json_error(array('message' => __('این پلن قبلاً کنسل شده است.', 'video-ads-rewards')));
    }
    
    // بررسی صحت مبلغ عودت
    $original_price = floatval($plan->price);
    
    if ($refund_amount < 0) {
        wp_send_json_error(array('message' => __('مبلغ عودت نمی‌تواند منفی باشد.', 'video-ads-rewards')));
    }
    
    if ($refund_amount > $original_price) {
        wp_send_json_error(array('message' => __('مبلغ عودت نمی‌تواند بیشتر از مبلغ اصلی پلن باشد.', 'video-ads-rewards')));
    }
    
    // محاسبه روزهای باقیمانده (برای نمایش در لاگ)
    $current_date = current_time('timestamp');
    $expire_date = strtotime($plan->expire_date);
    $purchase_date = strtotime($plan->purchase_date);
    
    $total_days = ($expire_date - $purchase_date) / (60 * 60 * 24);
    $remaining_days = max(0, ($expire_date - $current_date) / (60 * 60 * 24));
    $used_days = $total_days - $remaining_days;
    
    error_log("📅 روزهای کل: $total_days, روزهای استفاده شده: $used_days, روزهای باقیمانده: $remaining_days");
    
    // 1. کنسل کردن پلن و ذخیره مبلغ عودت
    $result = $wpdb->update(
        "{$wpdb->prefix}var_user_plans",
        array(
            'status' => 'cancelled',
            'cancelled_at' => current_time('mysql'),
            'refund_amount' => $refund_amount,
            'cancellation_reason' => $reason,
            'updated_at' => current_time('mysql')
        ),
        array('id' => $plan_id)
    );
    
    if ($result === false) {
        error_log("❌ خطا در کنسل کردن پلن: " . $wpdb->last_error);
        wp_send_json_error(array('message' => __('خطا در کنسل کردن پلن.', 'video-ads-rewards')));
    }
    
    error_log("✅ پلن کنسل شد. مبلغ عودت ذخیره شده: $refund_amount");
    
    // 2. واریز مبلغ عودت به کیف پول کاربر (اگر مبلغ بیشتر از صفر باشد)
    if ($refund_amount > 0) {
        $wallet = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
            $user_id
        ));
        
        if (!$wallet) {
            // ایجاد کیف پول اگر وجود نداشته باشد
            $wpdb->insert("{$wpdb->prefix}var_wallets", array(
                'user_id' => $user_id,
                'balance' => $refund_amount,
                'last_updated' => current_time('mysql')
            ));
            error_log("✅ کیف پول جدید ایجاد شد. موجودی: $refund_amount");
        } else {
            $new_balance = floatval($wallet->balance) + $refund_amount;
            $new_total_earned = floatval($wallet->total_earned) + $refund_amount;
            
            $wpdb->update(
                "{$wpdb->prefix}var_wallets",
                array(
                    'balance' => $new_balance,
                    'total_earned' => $new_total_earned,
                    'last_updated' => current_time('mysql')
                ),
                array('user_id' => $user_id)
            );
            error_log("✅ کیف پول به‌روزرسانی شد. موجودی جدید: $new_balance");
        }
        
        // 3. ثبت تراکنش عودت
        $wpdb->insert("{$wpdb->prefix}var_transactions", array(
            'user_id' => $user_id,
            'amount' => $refund_amount,
            'type' => 'credit',
            'description' => sprintf('عودت مبلغ پلن کنسل شده (پلن ID: %d, مبلغ اصلی: %s تومان) - دلیل: %s', 
                $plan_id, 
                number_format($original_price),
                $reason
            ),
            'status' => 'completed',
            'created_at' => current_time('mysql')
        ));
        
        error_log("✅ تراکنش عودت ثبت شد. مبلغ: $refund_amount");
    } else {
        error_log("ℹ️ مبلغ عودت صفر است، واریزی انجام نمی‌شود.");
    }
    
    // 4. ارسال ایمیل به کاربر (اختیاری)
    $this->send_plan_cancellation_email($user_id, $plan_id, $refund_amount, $reason);
    
    error_log("🎉 عملیات کنسل پلن با موفقیت تکمیل شد");
    
    wp_send_json_success(array(
        'message' => sprintf(
            __('پلن با موفقیت کنسل شد.%s', 'video-ads-rewards'),
            $refund_amount > 0 ? ' مبلغ ' . number_format($refund_amount) . ' تومان به کیف پول کاربر واریز شد.' : ''
        ),
        'refund_amount' => $refund_amount,
        'plan_id' => $plan_id
    ));
}
/**
 * ایجاد پلن تستی برای دیباگ
 */
public function create_test_plan() {
    global $wpdb;
    
    // بررسی وجود کاربر
    $users = get_users(array('number' => 1));
    if (empty($users)) {
        return "هیچ کاربری وجود ندارد!";
    }
    
    $user = $users[0];
    $user_id = $user->ID;
    
    error_log("🔧 ایجاد پلن تستی برای کاربر: $user_id ({$user->user_login})");
    
    // بررسی وجود جدول
    $table_name = $wpdb->prefix . 'var_user_plans';
    $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$table_name'") == $table_name;
    
    if (!$table_exists) {
        error_log("❌ جدول $table_name وجود ندارد!");
        return "جدول وجود ندارد!";
    }
    
    // ایجاد پلن تستی
    $plan_data = array(
        'user_id' => $user_id,
        'plan_id' => 'pro',
        'purchase_date' => current_time('mysql'),
        'expire_date' => date('Y-m-d H:i:s', strtotime('+30 days')),
        'price' => 150000,
        'payment_method' => 'wallet',
        'status' => 'active',
        'created_at' => current_time('mysql'),
        'updated_at' => current_time('mysql')
    );
    
    error_log("📝 داده‌های پلن تستی: " . print_r($plan_data, true));
    
    $result = $wpdb->insert($table_name, $plan_data);
    
    if ($result === false) {
        $error = $wpdb->last_error;
        error_log("❌ خطا در ایجاد پلن تستی: $error");
        return "خطا: $error";
    }
    
    $new_id = $wpdb->insert_id;
    error_log("✅ پلن تستی ایجاد شد. ID: $new_id");
    
    // بررسی ذخیره‌شدن
    $check = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table_name WHERE id = %d", $new_id));
    
    if ($check) {
        error_log("✅ تأیید: پلن در دیتابیس ذخیره شد");
        error_log("📋 اطلاعات ذخیره شده: " . print_r($check, true));
    } else {
        error_log("❌ تأیید ناموفق: پلن یافت نشد!");
    }
    
    return "پلن تستی با موفقیت ایجاد شد (ID: $new_id)";
}

/**
 * صفحه تست در ادمین
 */
public function admin_test_page() {
    ?>
    <div class="wrap">
        <h1>تست سیستم پلن‌ها</h1>
        
        <div class="notice notice-info">
            <h3>بررسی سیستم</h3>
            <?php
            global $wpdb;
            $table_name = $wpdb->prefix . 'var_user_plans';
            $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$table_name'") == $table_name;
            
            echo "<p>جدول <strong>$table_name</strong>: " . ($table_exists ? '✅ وجود دارد' : '❌ وجود ندارد') . "</p>";
            
            if ($table_exists) {
                $count = $wpdb->get_var("SELECT COUNT(*) FROM $table_name");
                echo "<p>تعداد پلن‌ها در جدول: <strong>$count</strong></p>";
                
                $columns = $wpdb->get_results("SHOW COLUMNS FROM $table_name");
                echo "<p>ستون‌های جدول:</p>";
                echo "<ul>";
                foreach ($columns as $col) {
                    echo "<li><strong>{$col->Field}</strong> - {$col->Type} - {$col->Null} - Default: {$col->Default}</li>";
                }
                echo "</ul>";
                
                if ($count > 0) {
                    $plans = $wpdb->get_results("SELECT * FROM $table_name ORDER BY id DESC LIMIT 5");
                    echo "<p>آخرین پلن‌ها:</p>";
                    echo "<pre>";
                    foreach ($plans as $plan) {
                        print_r($plan);
                    }
                    echo "</pre>";
                }
            }
            ?>
        </div>
        
        <div class="card">
            <h3>عملیات تست</h3>
            <form method="post">
                <input type="hidden" name="var_test_action" value="create_test_plan">
                <?php wp_nonce_field('var_test_action', 'var_test_nonce'); ?>
                <p>
                    <button type="submit" class="button button-primary">ایجاد پلن تستی</button>
                    <span class="description">یک پلن تستی برای کاربر اول ایجاد می‌کند</span>
                </p>
            </form>
            
            <?php
            if (isset($_POST['var_test_action']) && $_POST['var_test_action'] == 'create_test_plan') {
                if (wp_verify_nonce($_POST['var_test_nonce'], 'var_test_action')) {
                    $result = $this->create_test_plan();
                    echo "<div class='notice notice-success'><p>$result</p></div>";
                }
            }
            ?>
        </div>
        
        <div class="card">
            <h3>بررسی پلن‌های تعریف شده</h3>
            <pre><?php print_r($this->plans); ?></pre>
        </div>
        
        <div class="card">
            <h3>بررسی کیف پول کاربران</h3>
            <?php
            $wallets = $wpdb->get_results("SELECT user_id, balance FROM {$wpdb->prefix}var_wallets LIMIT 5");
            if ($wallets) {
                echo "<ul>";
                foreach ($wallets as $wallet) {
                    $user = get_user_by('id', $wallet->user_id);
                    $username = $user ? $user->user_login : 'نامشخص';
                    echo "<li>کاربر $username (ID: {$wallet->user_id}) - موجودی: " . number_format($wallet->balance) . " تومان</li>";
                }
                echo "</ul>";
            } else {
                echo "<p>هیچ کیف پولی یافت نشد</p>";
            }
            ?>
        </div>
    </div>
    <?php
}

// اضافه کردن به منوی ادمین

/**
 * شورت‌کد برای نمایش پلن‌ها
 */
/**
 * شورت‌کد برای نمایش پلن‌ها - نسخه دیباگ
 */
/**
 * شورت‌کد برای نمایش پلن‌ها - با محدودیت
 */
public function shortcode_simple_plans() {
    if (!is_user_logged_in()) {
        return '<div class="var-login-required">لطفاً برای مشاهده پلن‌ها وارد شوید.</div>';
    }
    
    $user_id = get_current_user_id();
    $current_plan = $this->get_user_plan($user_id);
    $purchase_check = $this->can_purchase_new_plan($user_id);
    
    ob_start();
    ?>
    <div class="var-plans-container">
        <h2>پلن‌های عضویت</h2>
        
        <!-- نمایش وضعیت خرید -->
        <?php if (!$purchase_check['can_purchase'] && $purchase_check['current_plan']): ?>
            <div class="var-purchase-restriction">
                <div class="var-restriction-alert">
                    <h4>⚠️ توجه</h4>
                    <p><?php echo $purchase_check['reason']; ?></p>
                    
                    <?php if ($purchase_check['current_plan']): ?>
                        <div class="var-current-plan-details">
                            <p><strong>پلن فعلی شما:</strong> 
                                <?php echo $this->plans[$purchase_check['current_plan']->plan_id]['name'] ?? $purchase_check['current_plan']->plan_id; ?>
                            </p>
                            <p><strong>تاریخ انقضا:</strong> 
                                <?php echo date_i18n('Y/m/d H:i', strtotime($purchase_check['current_plan']->expire_date)); ?>
                                (<?php echo $purchase_check['days_remaining']; ?> روز باقی‌مانده)
                            </p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php elseif ($purchase_check['can_purchase'] && $purchase_check['reason']): ?>
            <div class="var-purchase-notice">
                <div class="var-notice-info">
                    <p>ℹ️ <?php echo $purchase_check['reason']; ?></p>
                </div>
            </div>
        <?php endif; ?>
        
        <p class="var-current-plan-info">
            پلن فعلی شما: <strong><?php echo $current_plan['plan_name']; ?></strong>
            <?php if ($current_plan['expire_date']): ?>
                - انقضا: <?php echo date_i18n('Y/m/d H:i', strtotime($current_plan['expire_date'])); ?>
                <?php 
                $days_left = floor((strtotime($current_plan['expire_date']) - current_time('timestamp')) / (60 * 60 * 24));
                if ($days_left > 0) {
                    echo "<small>($days_left روز باقی مانده)</small>";
                }
                ?>
            <?php endif; ?>
        </p>
        
        <div class="var-plans-grid">
            <?php foreach ($this->plans as $plan_id => $plan): ?>
                <?php
                $can_buy = $purchase_check['can_purchase'];
                $is_current_plan = $current_plan['plan_id'] == $plan_id;
                $is_higher_plan = false;
                
                // بررسی آیا پلن انتخابی بالاتر از پلن فعلی است
                $plan_levels = array('free' => 0, 'basic' => 1, 'pro' => 2, 'vip' => 3);
                $current_level = $plan_levels[$current_plan['plan_id']] ?? 0;
                $selected_level = $plan_levels[$plan_id] ?? 0;
                
                if ($selected_level > $current_level) {
                    $is_higher_plan = true;
                }
                ?>
                
                <div class="var-plan-card <?php echo $is_current_plan ? 'var-current-plan' : ''; ?> 
                     <?php echo !$can_buy && !$is_current_plan ? 'var-plan-disabled' : ''; ?>">
                    <h3><?php echo esc_html($plan['name']); ?></h3>
                    
                    <?php if (!$can_buy && !$is_current_plan && $is_higher_plan): ?>
                        <div class="var-plan-upgrade-badge">
                            ⬆️ ارتقا پس از انقضا
                        </div>
                    <?php endif; ?>
                    
                    <div class="var-plan-price">
                        <?php echo number_format($plan['price']); ?> تومان
                    </div>
                    <div class="var-plan-duration">
                        <?php echo $plan['duration']; ?> روز
                    </div>
                    
                    <ul class="var-plan-features">
                        <?php foreach ($plan['features'] as $feature): ?>
                            <li><?php echo esc_html($feature); ?></li>
                        <?php endforeach; ?>
                    </ul>
                    
                    <div class="var-plan-actions">
                        <?php if ($is_current_plan): ?>
                            <button class="var-btn var-btn-disabled" disabled>
                                ✅ پلن فعال شما
                            </button>
                            <div class="var-plan-expire-info">
                                <?php if ($current_plan['expire_date']): ?>
                                    <?php 
                                    $days_left = floor((strtotime($current_plan['expire_date']) - current_time('timestamp')) / (60 * 60 * 24));
                                    if ($days_left <= 3): ?>
                                        <small style="color: #dc3545;">پلن شما به زودی منقضی می‌شود</small>
                                    <?php else: ?>
                                        <small><?php echo $days_left; ?> روز تا انقضا</small>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        <?php elseif (!$can_buy): ?>
                            <button class="var-btn var-btn-disabled" disabled
                                    title="<?php echo esc_attr($purchase_check['reason']); ?>">
                                ⏳ در انتظار انقضا
                            </button>
                            <div class="var-plan-wait-info">
                                <small><?php echo $purchase_check['days_remaining']; ?> روز باقی مانده</small>
                                <?php if ($is_higher_plan): ?>
                                    <br><small>پس از انقضا می‌توانید ارتقا دهید</small>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <button class="var-btn var-buy-plan-btn" 
                                    data-plan-id="<?php echo esc_attr($plan_id); ?>"
                                    data-plan-name="<?php echo esc_attr($plan['name']); ?>"
                                    data-plan-price="<?php echo $plan['price']; ?>">
                                <?php echo $is_higher_plan ? '⬆️ ارتقای پلن' : 'خرید پلن'; ?>
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    
    <!-- مدال تأیید خرید -->
    <div id="var-buy-plan-modal" style="display:none;">
        <div class="var-modal-content">
            <h3 id="var-buy-plan-title">تأیید خرید پلن</h3>
            <p>آیا مطمئن هستید که می‌خواهید پلن <strong id="var-modal-plan-name"></strong> را خریداری کنید؟</p>
            <p>مبلغ: <strong id="var-modal-plan-price"></strong> تومان</p>
            <p>این مبلغ از کیف پول شما کسر خواهد شد.</p>
            
            <div class="var-modal-buttons">
                <button id="var-confirm-buy-plan" class="button button-primary">تأیید و خرید</button>
                <button id="var-cancel-buy-plan" class="button">انصراف</button>
            </div>
            
            <div id="var-buy-plan-message"></div>
        </div>
    </div>
    
    <style>
    .var-purchase-restriction {
        background: #fff3cd;
        border: 1px solid #ffeaa7;
        border-radius: 8px;
        padding: 20px;
        margin: 20px 0;
    }
    
    .var-restriction-alert h4 {
        margin-top: 0;
        color: #856404;
    }
    
    .var-current-plan-details {
        background: white;
        padding: 15px;
        border-radius: 6px;
        margin-top: 15px;
        border: 1px solid #ddd;
    }
    
    .var-purchase-notice {
        background: #d4edda;
        border: 1px solid #c3e6cb;
        border-radius: 8px;
        padding: 15px;
        margin: 20px 0;
        color: #155724;
    }
    
    .var-plan-card.var-plan-disabled {
        opacity: 0.7;
        position: relative;
    }
    
    .var-plan-card.var-plan-disabled:after {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        bottom: 0;
        background: rgba(255,255,255,0.5);
        cursor: not-allowed;
    }
    
    .var-plan-upgrade-badge {
        background: #ffc107;
        color: #856404;
        padding: 5px 10px;
        border-radius: 20px;
        font-size: 12px;
        font-weight: bold;
        display: inline-block;
        margin-bottom: 10px;
    }
    
    .var-plan-wait-info {
        text-align: center;
        margin-top: 10px;
        color: #6c757d;
        font-size: 12px;
    }
    
    .var-plan-expire-info {
        text-align: center;
        margin-top: 10px;
        color: #28a745;
        font-size: 12px;
    }
    
    .var-plans-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
        gap: 20px;
        margin: 30px 0;
    }
    
    .var-plan-card {
        background: white;
        border-radius: 12px;
        padding: 30px;
        box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        transition: transform 0.3s ease;
        border: 2px solid #ddd;
        position: relative;
    }
    
    .var-plan-card.var-current-plan {
        border-color: #28a745;
        background: #f8fff9;
    }
    
    .var-plan-card:not(.var-plan-disabled):hover {
        transform: translateY(-5px);
    }
    
    .var-plan-card h3 {
        margin-top: 0;
        color: #333;
        font-size: 24px;
        border-bottom: 2px solid #f0f0f0;
        padding-bottom: 15px;
    }
    
    .var-plan-price {
        font-size: 28px;
        font-weight: bold;
        color: #0073aa;
        margin: 20px 0;
    }
    
    .var-plan-duration {
        background: #f0f0f0;
        padding: 8px 15px;
        border-radius: 20px;
        display: inline-block;
        margin-bottom: 20px;
        font-weight: bold;
    }
    
    .var-plan-features {
        list-style: none;
        padding: 0;
        margin: 20px 0;
        text-align: right;
    }
    
    .var-plan-features li {
        padding: 8px 0;
        border-bottom: 1px dashed #eee;
        position: relative;
        padding-right: 25px;
    }
    
    .var-plan-features li:before {
        content: "✓";
        position: absolute;
        right: 0;
        color: #28a745;
        font-weight: bold;
    }
    
    .var-btn {
        display: block;
        width: 100%;
        padding: 12px;
        background: #0073aa;
        color: white;
        border: none;
        border-radius: 8px;
        cursor: pointer;
        font-weight: bold;
        font-size: 16px;
        transition: background 0.3s ease;
    }
    
    .var-btn:hover:not(:disabled) {
        background: #005a87;
    }
    
    .var-btn-disabled {
        background: #6c757d;
        cursor: not-allowed;
    }
    
    #var-buy-plan-modal {
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background: rgba(0,0,0,0.5);
        z-index: 9999;
        display: flex;
        align-items: center;
        justify-content: center;
    }
    
    .var-modal-content {
        background: white;
        padding: 30px;
        border-radius: 8px;
        max-width: 500px;
        width: 90%;
    }
    
    .var-modal-buttons {
        display: flex;
        gap: 10px;
        margin-top: 20px;
    }
    </style>
    
    <script>
    jQuery(document).ready(function($) {
        $('.var-buy-plan-btn').on('click', function() {
            console.log('دکمه خرید کلیک شد');
            
            var planId = $(this).data('plan-id');
            var planName = $(this).data('plan-name');
            var planPrice = $(this).data('plan-price');
            
            console.log('پلن انتخاب شده:', planId, '-', planName, '-', planPrice);
            
            $('#var-modal-plan-name').text(planName);
            $('#var-modal-plan-price').text(planPrice.toLocaleString());
            $('#var-buy-plan-message').html('');
            
            $('#var-buy-plan-modal').data('plan-id', planId);
            $('#var-buy-plan-modal').show();
            
            console.log('مدال نمایش داده شد');
        });
        
        $('#var-cancel-buy-plan').on('click', function() {
            console.log('انصراف از خرید');
            $('#var-buy-plan-modal').hide();
        });
        
        $('#var-confirm-buy-plan').on('click', function() {
            console.log('تأیید خرید کلیک شد');
            
            var button = $(this);
            var originalText = button.text();
            var planId = $('#var-buy-plan-modal').data('plan-id');
            
            console.log('خرید پلن:', planId);
            
            button.prop('disabled', true).text('در حال پردازش...');
            $('#var-buy-plan-message').html('<p class="var-message-loading">در حال پردازش درخواست...</p>');
            
            var nonce = typeof var_ajax !== 'undefined' ? var_ajax.nonce : '';
            
            $.ajax({
                url: typeof ajaxurl !== 'undefined' ? ajaxurl : '<?php echo admin_url("admin-ajax.php"); ?>',
                type: 'POST',
                data: {
                    action: 'var_purchase_plan',
                    plan_id: planId,
                    payment_method: 'wallet',
                    nonce: nonce
                },
                success: function(response) {
                    console.log('پاسخ Ajax:', response);
                    
                    if (response.success) {
                        $('#var-buy-plan-message').html(
                            '<div class="var-message-success">' + 
                            response.data.message + 
                            '<br>صفحه در حال رفرش شدن است...</div>'
                        );
                        
                        setTimeout(function() {
                            location.reload();
                        }, 3000);
                    } else {
                        var errorMessage = response.data ? response.data.message : 'خطا در خرید پلن';
                        if (response.data && response.data.code === 'active_plan_exists') {
                            errorMessage += '<br><small>لطفاً منتظر انقضای پلن فعلی باشید.</small>';
                        }
                        
                        $('#var-buy-plan-message').html(
                            '<div class="var-message-error">' + errorMessage + '</div>'
                        );
                        button.prop('disabled', false).text(originalText);
                    }
                },
                error: function(xhr, status, error) {
                    console.log('خطای Ajax:', error);
                    $('#var-buy-plan-message').html(
                        '<div class="var-message-error">خطا در ارتباط با سرور: ' + error + '</div>'
                    );
                    button.prop('disabled', false).text(originalText);
                }
            });
        });
        
        $(document).on('click', function(e) {
            if ($(e.target).attr('id') === 'var-buy-plan-modal') {
                $('#var-buy-plan-modal').hide();
            }
        });
    });
    </script>
    <?php
    return ob_get_clean();
}
/**
 * نمایش کیف پول کاربران برای تست
 */
public function test_user_wallets() {
    global $wpdb;
    
    $users = get_users(array('number' => 5));
    
    echo '<div class="notice notice-info">';
    echo '<h3>بررسی کیف پول کاربران</h3>';
    
    foreach ($users as $user) {
        $wallet = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
            $user->ID
        ));
        
        echo '<p>';
        echo 'کاربر: <strong>' . $user->user_login . '</strong> (ID: ' . $user->ID . ') - ';
        
        if ($wallet) {
            echo 'موجودی: <strong>' . number_format($wallet->balance) . ' تومان</strong>';
            
            // دکمه افزایش موجودی برای تست
            echo ' <button class="button button-small var-add-test-balance" data-user-id="' . $user->ID . '" data-user-name="' . esc_attr($user->user_login) . '">+10,000 تومان</button>';
        } else {
            echo 'کیف پول ندارد';
            echo ' <button class="button button-small var-create-wallet" data-user-id="' . $user->ID . '" data-user-name="' . esc_attr($user->user_login) . '">ایجاد کیف پول</button>';
        }
        
        echo '</p>';
    }
    
    echo '</div>';
    
    ?>
    <script>
    jQuery(document).ready(function($) {
        // افزایش موجودی برای تست
        $('.var-add-test-balance').on('click', function() {
            var userId = $(this).data('user-id');
            var userName = $(this).data('user-name');
            var button = $(this);
            
            if (!confirm('آیا می‌خواهید 10,000 تومان به کیف پول ' + userName + ' اضافه کنید؟')) {
                return;
            }
            
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'var_add_test_balance',
                    user_id: userId,
                    amount: 10000,
                    nonce: '<?php echo wp_create_nonce("var_admin_nonce"); ?>'
                },
                beforeSend: function() {
                    button.prop('disabled', true).text('در حال پردازش...');
                },
                success: function(response) {
                    if (response.success) {
                        alert('موجودی با موفقیت اضافه شد!');
                        location.reload();
                    } else {
                        alert(response.data.message || 'خطا در اضافه کردن موجودی');
                        button.prop('disabled', false).text('+10,000 تومان');
                    }
                },
                error: function() {
                    alert('خطا در ارتباط با سرور');
                    button.prop('disabled', false).text('+10,000 تومان');
                }
            });
        });
        
        // ایجاد کیف پول
        $('.var-create-wallet').on('click', function() {
            var userId = $(this).data('user-id');
            var button = $(this);
            
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'var_create_wallet',
                    user_id: userId,
                    nonce: '<?php echo wp_create_nonce("var_admin_nonce"); ?>'
                },
                beforeSend: function() {
                    button.prop('disabled', true).text('در حال ایجاد...');
                },
                success: function(response) {
                    if (response.success) {
                        alert('کیف پول با موفقیت ایجاد شد!');
                        location.reload();
                    } else {
                        alert(response.data.message || 'خطا در ایجاد کیف پول');
                        button.prop('disabled', false).text('ایجاد کیف پول');
                    }
                },
                error: function() {
                    alert('خطا در ارتباط با سرور');
                    button.prop('disabled', false).text('ایجاد کیف پول');
                }
            });
        });
    });
    </script>
    <?php
}

/**
 * Ajax برای اضافه کردن موجودی تست
 */
public function ajax_add_test_balance() {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => 'دسترسی غیرمجاز'));
    }
    
    if (!wp_verify_nonce($_POST['nonce'], 'var_admin_nonce')) {
        wp_send_json_error(array('message' => 'خطای امنیتی'));
    }
    
    $user_id = intval($_POST['user_id']);
    $amount = floatval($_POST['amount']);
    
    global $wpdb;
    
    // بررسی وجود کیف پول
    $wallet = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
        $user_id
    ));
    
    if ($wallet) {
        // به‌روزرسانی موجودی
        $new_balance = floatval($wallet->balance) + $amount;
        $wpdb->update(
            "{$wpdb->prefix}var_wallets",
            array('balance' => $new_balance),
            array('user_id' => $user_id)
        );
    } else {
        // ایجاد کیف پول جدید
        $wpdb->insert("{$wpdb->prefix}var_wallets", array(
            'user_id' => $user_id,
            'balance' => $amount,
            'total_deposited' => $amount,
            'last_updated' => current_time('mysql')
        ));
    }
    
    // ثبت تراکنش
    $user = get_user_by('id', $user_id);
    $wpdb->insert("{$wpdb->prefix}var_transactions", array(
        'user_id' => $user_id,
        'amount' => $amount,
        'type' => 'deposit',
        'description' => 'افزایش موجودی تست توسط ادمین',
        'status' => 'completed',
        'created_at' => current_time('mysql')
    ));
    
    wp_send_json_success(array(
        'message' => 'موجودی با موفقیت اضافه شد'
    ));
}

/**
 * Ajax برای ایجاد کیف پول
 */
public function ajax_create_wallet() {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => 'دسترسی غیرمجاز'));
    }
    
    if (!wp_verify_nonce($_POST['nonce'], 'var_admin_nonce')) {
        wp_send_json_error(array('message' => 'خطای امنیتی'));
    }
    
    $user_id = intval($_POST['user_id']);
    
    global $wpdb;
    
    // بررسی وجود کیف پول
    $existing = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
        $user_id
    ));
    
    if ($existing > 0) {
        wp_send_json_error(array('message' => 'کاربر از قبل کیف پول دارد'));
    }
    
    // ایجاد کیف پول جدید
    $result = $wpdb->insert("{$wpdb->prefix}var_wallets", array(
        'user_id' => $user_id,
        'balance' => 0,
        'last_updated' => current_time('mysql')
    ));
    
    if ($result) {
        wp_send_json_success(array(
            'message' => 'کیف پول با موفقیت ایجاد شد'
        ));
    } else {
        wp_send_json_error(array(
            'message' => 'خطا در ایجاد کیف پول: ' . $wpdb->last_error
        ));
    }
}
public function ajax_test() {
    wp_send_json_success(array(
        'message' => 'Ajax کار می‌کند!',
        'timestamp' => current_time('mysql'),
        'user_id' => get_current_user_id()
    ));
}
/**
 * بررسی آیا کاربر می‌تواند پلن جدید بخرد
 */
public function can_purchase_new_plan($user_id) {
    global $wpdb;
    
    error_log("🔍 بررسی امکان خرید پلن جدید برای کاربر: $user_id");
    
    // دریافت پلن فعال کاربر
    $active_plan = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_user_plans 
        WHERE user_id = %d 
        AND status = 'active'
        AND expire_date > NOW()
        ORDER BY expire_date DESC 
        LIMIT 1",
        $user_id
    ));
    
    if (!$active_plan) {
        error_log("✅ کاربر پلن فعال ندارد - می‌تواند خرید کند");
        return array(
            'can_purchase' => true,
            'reason' => '',
            'current_plan' => null,
            'days_remaining' => 0
        );
    }
    
    // محاسبه روزهای باقی‌مانده
    $current_time = current_time('timestamp');
    $expire_time = strtotime($active_plan->expire_date);
    $days_remaining = floor(($expire_time - $current_time) / (60 * 60 * 24));
    
    // اگر کمتر از 3 روز به انقضا مانده، اجازه خرید بده
    if ($days_remaining <= 3) {
        error_log("✅ کمتر از 3 روز به انقضا مانده - می‌تواند خرید کند");
        return array(
            'can_purchase' => true,
            'reason' => sprintf('پلن فعلی شما کمتر از %d روز دیگر منقضی می‌شود.', $days_remaining),
            'current_plan' => $active_plan,
            'days_remaining' => $days_remaining
        );
    }
    
    error_log("❌ کاربر پلن فعال دارد - نمی‌تواند خرید کند. روزهای باقی‌مانده: $days_remaining");
    
    return array(
        'can_purchase' => false,
        'reason' => sprintf(
            'شما در حال حاضر پلن فعال دارید (%s). لطفاً پس از انقضای پلن فعلی (حدود %d روز دیگر) اقدام به خرید پلن جدید کنید.',
            $this->plans[$active_plan->plan_id]['name'] ?? $active_plan->plan_id,
            $days_remaining
        ),
        'current_plan' => $active_plan,
        'days_remaining' => $days_remaining
    );
}
/**
 * صادرات گزارش ویدیو به Excel
 */
public function ajax_export_video_report() {
    if (!current_user_can('manage_options')) {
        wp_die(__('شما مجوز انجام این کار را ندارید.', 'video-ads-rewards'));
    }
    
    if (!wp_verify_nonce($_POST['nonce'], 'var_admin_nonce')) {
        wp_die(__('خطای امنیتی.', 'video-ads-rewards'));
    }
    
    $video_id = intval($_POST['video_id']);
    
    if (!$video_id) {
        wp_die(__('ویدیو نامعتبر است.', 'video-ads-rewards'));
    }
    
    global $wpdb;
    
    // دریافت اطلاعات ویدیو
    $video = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_videos WHERE id = %d",
        $video_id
    ));
    
    if (!$video) {
        wp_die(__('ویدیو یافت نشد.', 'video-ads-rewards'));
    }
    
    // دریافت تمام بازدیدهای ویدیو
    $views = $wpdb->get_results($wpdb->prepare(
        "SELECT vv.*, u.user_login, u.display_name, u.user_email
         FROM {$wpdb->prefix}var_video_views vv
         LEFT JOIN {$wpdb->users} u ON vv.user_id = u.ID
         WHERE vv.video_id = %d
         ORDER BY vv.created_at DESC",
        $video_id
    ));
    
    // ایجاد فایل Excel با PHPExcel یا روش ساده‌تر
    $this->generate_excel_report($video, $views);
    
    wp_die();
}

/**
 * تولید فایل Excel گزارش
 */
private function generate_excel_report($video, $views) {
    // هدرهای Excel
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="video-report-' . $video->id . '-' . date('Y-m-d') . '.xlsx"');
    header('Cache-Control: max-age=0');
    
    // ایجاد فایل با روش ساده
    $output = fopen('php://output', 'w');
    
    // هدر فایل
    fwrite($output, pack("CCC", 0xef, 0xbb, 0xbf)); // UTF-8 BOM
    
    // هدرهای ستون‌ها
    $headers = array(
        'تاریخ بازدید',
        'نام کاربر',
        'ایمیل',
        'زمان تماشا (ثانیه)',
        'درصد تکمیل',
        'پاداش دریافتی (تومان)',
        'وضعیت',
        'تاریخ ثبت'
    );
    
    fputcsv($output, $headers, ',');
    
    // داده‌ها
    foreach ($views as $view) {
        $percentage = $video->duration > 0 ? ($view->watch_time / $video->duration) * 100 : 0;
        $status = $view->is_completed ? 'تکمیل شده' : 'ناتمام';
        
        $row = array(
            $view->view_date,
            $view->display_name ?: $view->user_login,
            $view->user_email,
            $view->watch_time,
            number_format($percentage, 1) . '%',
            number_format($view->reward_earned),
            $status,
            $view->created_at
        );
        
        fputcsv($output, $row, ',');
    }
    
    fclose($output);
    exit;
}
/**
 * اضافه کردن یک معرف به کاربر - ساده و مستقیم
 */
public function add_referrer_to_user_unlimited($referred_id, $referrer_id) {
    global $wpdb;
    
    error_log("➕ درخواست اضافه کردن معرف: کاربر $referred_id ← معرف $referrer_id");
    
    // ۱. بررسی اولیه
    if ($referred_id == $referrer_id) {
        error_log("❌ کاربر نمی‌تواند معرف خودش باشد");
        return array('success' => false, 'message' => 'شما نمی‌توانید معرف خودتان باشید.');
    }
    
    // ۲. بررسی وجود کاربران
    $referred_user = get_user_by('id', $referred_id);
    $referrer_user = get_user_by('id', $referrer_id);
    
    if (!$referred_user) {
        error_log("❌ کاربر $referred_id وجود ندارد");
        return array('success' => false, 'message' => 'کاربر یافت نشد.');
    }
    
    if (!$referrer_user) {
        error_log("❌ معرف $referrer_id وجود ندارد");
        return array('success' => false, 'message' => 'معرف یافت نشد.');
    }
    
    error_log("✅ کاربران تأیید شدند: " . $referred_user->user_login . " ← " . $referrer_user->user_login);
    
    // ۳. بررسی اینکه آیا قبلاً این معرف ثبت شده
    $existing = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}var_referrals 
        WHERE referrer_id = %d AND referred_id = %d AND status = 'active'",
        $referrer_id, $referred_id
    ));
    
    if ($existing) {
        error_log("⚠️ این معرف قبلاً برای کاربر ثبت شده است (ID: $existing)");
        return array('success' => false, 'message' => 'این کاربر قبلاً به عنوان معرف شما ثبت شده است.');
    }
    
    // ۴. شمارش تعداد معرف‌های فعلی (برای اطلاع)
    $referrer_count = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}var_referrals 
        WHERE referred_id = %d AND status = 'active'",
        $referred_id
    ));
    
    error_log("📊 کاربر $referred_id در حال حاضر $referrer_count معرف دارد");
    
    // ۵. ثبت معرف جدید
    $data = array(
        'referrer_id' => $referrer_id,
        'referred_id' => $referred_id,
        'referral_code' => (string) $referrer_id,
        'earnings' => 0,
        'status' => 'active',
        'created_at' => current_time('mysql')
    );
    
    error_log("📝 داده‌ها برای ثبت: " . print_r($data, true));
    
    $result = $wpdb->insert($wpdb->prefix . 'var_referrals', $data);
    
    if ($result === false) {
        $error = $wpdb->last_error;
        error_log("❌ خطا در ثبت معرف: $error");
        return array('success' => false, 'message' => 'خطا در ثبت معرف: ' . $error);
    }
    
    $new_id = $wpdb->insert_id;
    error_log("✅ معرف جدید ثبت شد! ID: $new_id");
    error_log("🎉 کاربر $referred_id اکنون " . ($referrer_count + 1) . " معرف دارد");
    
    return array(
        'success' => true,
        'message' => 'معرف با موفقیت اضافه شد!',
        'id' => $new_id,
        'referrer_name' => $referrer_user->display_name ?: $referrer_user->user_login,
        'total_referrers' => $referrer_count + 1
    );
}
/**
 * دریافت تمام معرف‌های یک کاربر
 */
public function get_user_referrers_simple($user_id) {
    global $wpdb;
    
    return $wpdb->get_results($wpdb->prepare(
        "SELECT r.*, u.user_login, u.display_name, u.user_email
         FROM {$wpdb->prefix}var_referrals r
         LEFT JOIN {$wpdb->users} u ON r.referrer_id = u.ID
         WHERE r.referred_id = %d AND r.status = 'active'
         ORDER BY r.created_at ASC",
        $user_id
    ));
}
/**
 * پرداخت پورسانت به یک معرف خاص - ساده
 */
private function pay_commission_to_referrer_simple($referrer_id, $referred_id, $original_amount, $commission, $source_type, $source_id, $description) {
    global $wpdb;
    
    // ۱. ایجاد کیف پول اگر وجود ندارد
    $this->create_wallet_if_not_exists($referrer_id);
    
    // ۲. ثبت در referral_earnings
    $wpdb->insert("{$wpdb->prefix}var_referral_earnings", array(
        'referrer_id' => $referrer_id,
        'referred_id' => $referred_id,
        'amount' => $commission,
        'source_type' => $source_type,
        'source_id' => $source_id,
        'description' => $description,
        'created_at' => current_time('mysql')
    ));
    
    // ۳. افزایش موجودی کیف پول معرف
    $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->prefix}var_wallets 
        SET balance = balance + %f,
            referral_earnings = COALESCE(referral_earnings, 0) + %f,
            total_earned = total_earned + %f
        WHERE user_id = %d",
        $commission, $commission, $commission, $referrer_id
    ));
    
    // ۴. ثبت تراکنش
    $wpdb->insert("{$wpdb->prefix}var_transactions", array(
        'user_id' => $referrer_id,
        'amount' => $commission,
        'type' => 'referral',
        'description' => "پورسانت از $description (مبلغ اصلی: " . number_format($original_amount) . " تومان)",
        'status' => 'completed',
        'created_at' => current_time('mysql')
    ));
    
    // ۵. افزایش مجموع درآمد معرف از این کاربر
    $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->prefix}var_referrals 
        SET earnings = earnings + %f 
        WHERE referrer_id = %d AND referred_id = %d",
        $commission, $referrer_id, $referred_id
    ));
    
    return $commission;
}
/**
 * پرداخت پورسانت به همه معرف‌های یک کاربر - ساده و مستقیم
 */
public function pay_commission_to_all_referrers_simple($referred_id, $amount, $source_type = 'video_view', $source_id = null, $description = '') {
    global $wpdb;
    
    error_log("💰 پرداخت پورسانت برای کاربر $referred_id");
    error_log("💵 مبلغ اصلی: " . number_format($amount) . " تومان");
    
    // دریافت تمام معرف‌ها
    $referrers = $this->get_user_referrers_simple($referred_id);
    
    if (empty($referrers)) {
        error_log("ℹ️ کاربر هیچ معرفی ندارد");
        return false;
    }
    
    error_log("👥 تعداد معرف‌ها: " . count($referrers));
    
    $total_commission = 0;
    
    foreach ($referrers as $referrer) {
        // محاسبه پورسانت (همان درصد برای همه)
        $commission = ($amount * VAR_REFERRAL_RATE) / 100;
        
        error_log("   👤 به معرف " . $referrer->referrer_id . 
                 " (" . ($referrer->display_name ?: $referrer->user_login) . ")" .
                 " پرداخت شد: " . number_format($commission) . " تومان");
        
        // پرداخت به این معرف
        $this->pay_commission_to_referrer_simple(
            $referrer->referrer_id,
            $referred_id,
            $amount,
            $commission,
            $source_type,
            $source_id,
            $description
        );
        
        $total_commission += $commission;
    }
    
    error_log("💰 مجموع پورسانت پرداختی: " . number_format($total_commission) . " تومان");
    error_log("✅ پرداخت به " . count($referrers) . " معرف تکمیل شد");
    
    return $total_commission;
}
/**
 * شورت‌کد ساده برای اضافه کردن معرف
 */
/**
 * شورت‌کد ساده برای اضافه کردن معرف
 */
public function shortcode_add_referrer_simple() {
    if (!is_user_logged_in()) {
        return '<p>لطفاً وارد شوید.</p>';
    }
    
    $user_id = get_current_user_id();
    $user = wp_get_current_user();
    
    // دریافت همه معرف‌های کاربر
    $referrers = $this->get_user_referrers_simple($user_id);
    
    ob_start();
    ?>
    <div class="var-simple-referrer">
        <h2>مدیریت معرف‌های من</h2>
        
        <div class="var-user-info">
            <p>👤 <strong><?php echo esc_html($user->display_name ?: $user->user_login); ?></strong></p>
            <p>🆔 کد کاربری شما: <code><?php echo $user_id; ?></code></p>
            <p>👥 تعداد معرف‌های فعلی: <strong><?php echo count($referrers); ?></strong></p>
        </div>
        
        <?php 
        // پیام موفقیت/خطا
        if (isset($_GET['message'])) {
            $message_type = isset($_GET['success']) && $_GET['success'] == '1' ? 'success' : 'error';
            $message = urldecode($_GET['message']);
            echo '<div class="var-message var-' . $message_type . '">' . esc_html($message) . '</div>';
        }
        ?>
        
        <!-- فرم اضافه کردن معرف جدید -->
        <form method="post" class="var-simple-form">
            <input type="hidden" name="var_action" value="add_referrer">
            
            <div class="var-form-group">
                <label>کد معرف:</label>
                <input type="text" name="referrer_code" required 
                       placeholder="کد کاربری که می‌خواهید معرف شما باشد">
                <small>کد معرف = شناسه عددی کاربر</small>
            </div>
            
            <button type="submit" class="var-btn">اضافه کردن معرف</button>
        </form>
        
        <!-- لیست معرف‌های فعلی -->
        <div class="var-referrers-list">
            <h3>معرف‌های فعلی من:</h3>
            
            <?php if (!empty($referrers)): ?>
                <table class="var-simple-table">
                    <thead>
                        <tr>
                            <th>معرف</th>
                            <th>کد</th>
                            <th>درآمد از من</th>
                            <th>تاریخ ثبت</th>
                            <th>عملیات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($referrers as $referrer): ?>
                            <tr>
                                <td>
                                    <strong><?php echo esc_html($referrer->display_name ?: $referrer->user_login); ?></strong>
                                    <?php if ($referrer->user_email): ?>
                                        <br><small><?php echo esc_html($referrer->user_email); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><code><?php echo $referrer->referrer_id; ?></code></td>
                                <td class="var-earnings"><?php echo number_format(floatval($referrer->earnings)); ?> تومان</td>
                                <td><?php echo date_i18n('Y/m/d', strtotime($referrer->created_at)); ?></td>
                                <td>
                                    <form method="post" style="display:inline;">
                                        <input type="hidden" name="var_action" value="remove_referrer">
                                        <input type="hidden" name="referrer_id" value="<?php echo $referrer->referrer_id; ?>">
                                        <button type="submit" class="var-btn-remove" 
                                                onclick="return confirm('آیا مطمئن هستید که می‌خواهید این معرف را حذف کنید؟');">
                                            حذف
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p>📭 هنوز هیچ معرفی اضافه نکرده‌اید.</p>
            <?php endif; ?>
        </div>
        
        <div class="var-system-info">
            <h3>ℹ️ اطلاعات سیستم</h3>
            <div class="var-info-box">
                <p>✅ <strong>می‌توانید چندین معرف اضافه کنید</strong></p>
                <p>💰 <strong>هر بار که درآمد دارید</strong>، <?php echo VAR_REFERRAL_RATE; ?>% از آن به <strong>همه معرف‌های شما</strong> پرداخت می‌شود.</p>
                <p>🔗 <strong>کد معرف شما:</strong> <code><?php echo $user_id; ?></code></p>
            </div>
        </div>
    </div>
    
    <style>
    .var-simple-referrer {
        padding: 20px;
        max-width: 800px;
        margin: 0 auto;
    }
    
    .var-user-info {
        background: #f0f8ff;
        padding: 15px;
        border-radius: 8px;
        margin-bottom: 20px;
        border: 1px solid #d0e7ff;
    }
    
    .var-user-info code {
        background: #e7f3ff;
        padding: 2px 6px;
        border-radius: 4px;
        font-family: monospace;
    }
    
    .var-simple-form {
        background: white;
        padding: 20px;
        border-radius: 8px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        margin-bottom: 20px;
    }
    
    .var-form-group {
        margin-bottom: 15px;
    }
    
    .var-form-group label {
        display: block;
        font-weight: bold;
        margin-bottom: 5px;
    }
    
    .var-form-group input {
        width: 100%;
        padding: 10px;
        border: 1px solid #ddd;
        border-radius: 5px;
        font-size: 16px;
    }
    
    .var-form-group small {
        color: #666;
        font-size: 13px;
        display: block;
        margin-top: 5px;
    }
    
    .var-btn {
        background: #0073aa;
        color: white;
        border: none;
        padding: 10px 20px;
        border-radius: 5px;
        cursor: pointer;
        font-size: 16px;
    }
    
    .var-btn:hover {
        background: #005a87;
    }
    
    .var-btn-remove {
        background: #dc3545;
        color: white;
        border: none;
        padding: 5px 10px;
        border-radius: 3px;
        cursor: pointer;
        font-size: 14px;
    }
    
    .var-btn-remove:hover {
        background: #c82333;
    }
    
    .var-message {
        padding: 12px 15px;
        border-radius: 8px;
        margin: 15px 0;
        font-weight: bold;
    }
    
    .var-success {
        background: #d4edda;
        color: #155724;
        border: 1px solid #c3e6cb;
    }
    
    .var-error {
        background: #f8d7da;
        color: #721c24;
        border: 1px solid #f5c6cb;
    }
    
    .var-referrers-list {
        background: white;
        padding: 20px;
        border-radius: 8px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        margin-bottom: 20px;
    }
    
    .var-simple-table {
        width: 100%;
        border-collapse: collapse;
        margin: 15px 0;
    }
    
    .var-simple-table th {
        background: #f8f9fa;
        padding: 12px 15px;
        text-align: right;
        font-weight: 600;
        border-bottom: 2px solid #dee2e6;
    }
    
    .var-simple-table td {
        padding: 12px 15px;
        border-bottom: 1px solid #eee;
        text-align: right;
    }
    
    .var-simple-table tbody tr:hover {
        background: #f8f9fa;
    }
    
    .var-earnings {
        color: #28a745;
        font-weight: bold;
    }
    
    .var-system-info {
        background: white;
        padding: 20px;
        border-radius: 8px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.1);
    }
    
    .var-info-box {
        background: #e7f3ff;
        border: 1px solid #b3d7ff;
        border-radius: 8px;
        padding: 15px;
        color: #004085;
    }
    
    .var-info-box p {
        margin: 10px 0;
    }
    </style>
    <?php
    
    // پردازش فرم
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['var_action'])) {
        
        if ($_POST['var_action'] === 'add_referrer' && isset($_POST['referrer_code'])) {
            $referrer_code = sanitize_text_field($_POST['referrer_code']);
            
            // پیدا کردن کاربر معرف
            $referrer = $this->get_user_by_referral_code($referrer_code);
            
            if ($referrer) {
                // اضافه کردن معرف
                $success = $this->add_referrer_to_user_simple($user_id, $referrer->ID);
                
                if ($success) {
                    // ریدایرکت با پیام موفقیت
                    $redirect_url = add_query_arg(array(
                        'message' => urlencode('معرف با موفقیت اضافه شد!'),
                        'success' => '1'
                    ), get_permalink());
                    echo '<script>window.location.href = "' . esc_url($redirect_url) . '";</script>';
                    return ob_get_clean();
                } else {
                    // ریدایرکت با پیام خطا
                    $redirect_url = add_query_arg(array(
                        'message' => urlencode('خطا در اضافه کردن معرف. ممکن است قبلاً اضافه شده باشد.')
                    ), get_permalink());
                    echo '<script>window.location.href = "' . esc_url($redirect_url) . '";</script>';
                    return ob_get_clean();
                }
            } else {
                // ریدایرکت با پیام خطا
                $redirect_url = add_query_arg(array(
                    'message' => urlencode('کاربری با این کد یافت نشد.')
                ), get_permalink());
                echo '<script>window.location.href = "' . esc_url($redirect_url) . '";</script>';
                return ob_get_clean();
            }
        }
        
        if ($_POST['var_action'] === 'remove_referrer' && isset($_POST['referrer_id'])) {
            $referrer_id = intval($_POST['referrer_id']);
            global $wpdb;
            
            // حذف معرف
            $deleted = $wpdb->delete(
                "{$wpdb->prefix}var_referrals",
                array(
                    'referred_id' => $user_id,
                    'referrer_id' => $referrer_id
                )
            );
            
            if ($deleted) {
                // ریدایرکت با پیام موفقیت
                $redirect_url = add_query_arg(array(
                    'message' => urlencode('معرف با موفقیت حذف شد.'),
                    'success' => '1'
                ), get_permalink());
                echo '<script>window.location.href = "' . esc_url($redirect_url) . '";</script>';
                return ob_get_clean();
            }
        }
    }
    
    return ob_get_clean();
}
/**
 * شورت‌کد برای اضافه کردن معرف - بدون محدودیت تعداد
 */
public function shortcode_add_multiple_referrers() {
    if (!is_user_logged_in()) {
        return '<div class="var-login-required">لطفاً وارد شوید.</div>';
    }
    
    $user_id = get_current_user_id();
    $user = wp_get_current_user();
    
    // دریافت همه معرف‌های کاربر
    $referrers = $this->get_user_referrers_simple($user_id);
    
    ob_start();
    ?>
    <div class="var-multiple-referrers">
        <h2>📋 مدیریت معرف‌های من</h2>
        
        <div class="var-user-info">
            <p>👤 <strong><?php echo esc_html($user->display_name ?: $user->user_login); ?></strong></p>
            <p>🆔 کد کاربری شما: <code><?php echo $user_id; ?></code></p>
            <p>👥 تعداد معرف‌های فعلی: <strong><?php echo count($referrers); ?></strong></p>
        </div>
        
        <!-- فرم اضافه کردن معرف جدید -->
        <div class="var-add-form">
            <h3>➕ اضافه کردن معرف جدید</h3>
            <form method="post" id="var-add-referrer-form">
                <input type="hidden" name="action" value="add_referrer">
                <input type="hidden" name="user_id" value="<?php echo $user_id; ?>">
                
                <div class="var-form-group">
                    <label for="referrer_code">🔢 کد معرف:</label>
                    <input type="text" id="referrer_code" name="referrer_code" 
                           required placeholder="مثال: 123" 
                           pattern="\d+" title="فقط عدد وارد کنید">
                    <small>کد معرف = شناسه عددی کاربری که می‌خواهید معرف شما باشد</small>
                </div>
                
                <button type="submit" class="var-submit-btn">➕ اضافه کردن معرف</button>
            </form>
            <div id="var-form-message"></div>
        </div>
        
        <!-- لیست معرف‌های فعلی -->
        <div class="var-referrers-list">
            <h3>📋 لیست معرف‌های من</h3>
            
            <?php if (!empty($referrers)): ?>
                <div class="var-table-container">
                    <table class="var-referrers-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>معرف</th>
                                <th>کد</th>
                                <th>درآمد از من</th>
                                <th>تاریخ ثبت</th>
                                <th>عملیات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $counter = 1; ?>
                            <?php foreach ($referrers as $referrer): ?>
                                <tr>
                                    <td><?php echo $counter++; ?></td>
                                    <td>
                                        <strong><?php echo esc_html($referrer->display_name ?: $referrer->user_login); ?></strong>
                                        <?php if ($referrer->user_email): ?>
                                            <br><small><?php echo esc_html($referrer->user_email); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><code><?php echo $referrer->referrer_id; ?></code></td>
                                    <td class="var-earnings"><?php echo number_format(floatval($referrer->earnings)); ?> تومان</td>
                                    <td><?php echo date_i18n('Y/m/d', strtotime($referrer->created_at)); ?></td>
                                    <td>
                                        <form method="post" class="var-remove-form" 
                                              onsubmit="return confirm('آیا مطمئن هستید؟');">
                                            <input type="hidden" name="action" value="remove_referrer">
                                            <input type="hidden" name="referrer_id" value="<?php echo $referrer->referrer_id; ?>">
                                            <button type="submit" class="var-remove-btn" title="حذف">
                                                ❌ حذف
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="var-empty-list">
                    <p>📭 هنوز هیچ معرفی اضافه نکرده‌اید.</p>
                    <p>برای اضافه کردن معرف، کد کاربری شخص مورد نظر را در فرم بالا وارد کنید.</p>
                </div>
            <?php endif; ?>
        </div>
        
        <!-- اطلاعات سیستم -->
        <div class="var-system-info">
            <h3>ℹ️ اطلاعات سیستم</h3>
            <div class="var-info-box">
                <p>✅ <strong>می‌توانید چندین معرف اضافه کنید</strong> - هیچ محدودیتی در تعداد معرف‌ها وجود ندارد.</p>
                <p>💰 <strong>هر بار که درآمد دارید</strong>، <?php echo VAR_REFERRAL_RATE; ?>% از آن به <strong>همه معرف‌های شما</strong> پرداخت می‌شود.</p>
                <p>📊 <strong>مثال:</strong> اگر ۱۰۰۰ تومان درآمد داشته باشید و ۳ معرف داشته باشید، به هر معرف ۱۰۰ تومان پرداخت می‌شود (مجموع ۳۰۰ تومان).</p>
                <p>🔗 <strong>کد معرف شما:</strong> <code><?php echo $user_id; ?></code> - این کد را به دوستانتان بدهید تا شما را به عنوان معرف اضافه کنند.</p>
            </div>
        </div>
    </div>
    
    <script>
    jQuery(document).ready(function($) {
        // پردازش فرم با Ajax
        $('#var-add-referrer-form').on('submit', function(e) {
            e.preventDefault();
            
            var form = $(this);
            var formData = form.serialize();
            var submitBtn = form.find('.var-submit-btn');
            var originalText = submitBtn.text();
            
            // اعتبارسنجی اولیه
            var referrerCode = $('#referrer_code').val();
            if (!referrerCode || !/^\d+$/.test(referrerCode)) {
                $('#var-form-message').html(
                    '<div class="var-error">لطفاً یک کد عددی معتبر وارد کنید.</div>'
                );
                return;
            }
            
            submitBtn.prop('disabled', true).text('در حال پردازش...');
            $('#var-form-message').html('');
            
            // ارسال درخواست Ajax
            $.ajax({
                url: '<?php echo admin_url("admin-ajax.php"); ?>',
                type: 'POST',
                data: formData + '&_ajax_nonce=<?php echo wp_create_nonce("var_add_referrer"); ?>',
                success: function(response) {
                    if (response.success) {
                        $('#var-form-message').html(
                            '<div class="var-success">' + 
                            '✅ ' + response.data.message + 
                            '<br>👤 معرف: ' + response.data.referrer_name +
                            '<br>👥 تعداد کل معرف‌ها: ' + response.data.total_referrers +
                            '</div>'
                        );
                        
                        // پاک کردن فیلد
                        $('#referrer_code').val('');
                        
                        // رفرش صفحه بعد از 2 ثانیه
                        setTimeout(function() {
                            location.reload();
                        }, 2000);
                        
                    } else {
                        $('#var-form-message').html(
                            '<div class="var-error">❌ ' + response.data.message + '</div>'
                        );
                    }
                },
                error: function() {
                    $('#var-form-message').html(
                        '<div class="var-error">❌ خطا در ارتباط با سرور</div>'
                    );
                },
                complete: function() {
                    submitBtn.prop('disabled', false).text(originalText);
                }
            });
        });
    });
    </script>
    
    <style>
    .var-multiple-referrers {
        padding: 20px;
        max-width: 1000px;
        margin: 0 auto;
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    }
    
    .var-user-info {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
        padding: 20px;
        border-radius: 10px;
        margin-bottom: 20px;
    }
    
    .var-user-info p {
        margin: 5px 0;
        font-size: 16px;
    }
    
    .var-user-info code {
        background: rgba(255,255,255,0.2);
        padding: 2px 8px;
        border-radius: 4px;
        font-size: 18px;
    }
    
    .var-add-form {
        background: white;
        padding: 25px;
        border-radius: 10px;
        box-shadow: 0 3px 15px rgba(0,0,0,0.1);
        margin-bottom: 20px;
    }
    
    .var-add-form h3 {
        margin-top: 0;
        color: #333;
        border-bottom: 2px solid #f0f0f0;
        padding-bottom: 10px;
    }
    
    .var-form-group {
        margin-bottom: 15px;
    }
    
    .var-form-group label {
        display: block;
        font-weight: 600;
        margin-bottom: 8px;
        color: #555;
    }
    
    .var-form-group input {
        width: 100%;
        padding: 12px 15px;
        border: 2px solid #ddd;
        border-radius: 8px;
        font-size: 16px;
        transition: border-color 0.3s;
    }
    
    .var-form-group input:focus {
        border-color: #0073aa;
        outline: none;
    }
    
    .var-form-group small {
        display: block;
        color: #666;
        font-size: 13px;
        margin-top: 5px;
    }
    
    .var-submit-btn {
        background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
        color: white;
        border: none;
        padding: 12px 30px;
        border-radius: 8px;
        font-size: 16px;
        font-weight: bold;
        cursor: pointer;
        transition: transform 0.3s;
    }
    
    .var-submit-btn:hover {
        transform: translateY(-2px);
    }
    
    .var-submit-btn:disabled {
        opacity: 0.7;
        cursor: not-allowed;
    }
    
    #var-form-message {
        margin-top: 15px;
    }
    
    .var-success {
        background: #d4edda;
        color: #155724;
        padding: 12px 15px;
        border-radius: 8px;
        border: 1px solid #c3e6cb;
        margin: 10px 0;
    }
    
    .var-error {
        background: #f8d7da;
        color: #721c24;
        padding: 12px 15px;
        border-radius: 8px;
        border: 1px solid #f5c6cb;
        margin: 10px 0;
    }
    
    .var-referrers-list {
        background: white;
        padding: 25px;
        border-radius: 10px;
        box-shadow: 0 3px 15px rgba(0,0,0,0.1);
        margin-bottom: 20px;
    }
    
    .var-table-container {
        overflow-x: auto;
    }
    
    .var-referrers-table {
        width: 100%;
        border-collapse: collapse;
        min-width: 600px;
    }
    
    .var-referrers-table th {
        background: #f8f9fa;
        padding: 12px 15px;
        text-align: right;
        font-weight: 600;
        color: #495057;
        border-bottom: 2px solid #dee2e6;
    }
    
    .var-referrers-table td {
        padding: 12px 15px;
        border-bottom: 1px solid #eee;
        text-align: right;
    }
    
    .var-referrers-table tbody tr:hover {
        background: #f8f9fa;
    }
    
    .var-earnings {
        color: #28a745;
        font-weight: bold;
    }
    
    .var-remove-form {
        display: inline;
    }
    
    .var-remove-btn {
        background: #dc3545;
        color: white;
        border: none;
        padding: 6px 12px;
        border-radius: 4px;
        cursor: pointer;
        font-size: 13px;
    }
    
    .var-remove-btn:hover {
        background: #c82333;
    }
    
    .var-empty-list {
        text-align: center;
        padding: 40px 20px;
        color: #6c757d;
        border: 2px dashed #dee2e6;
        border-radius: 8px;
    }
    
    .var-system-info {
        background: white;
        padding: 25px;
        border-radius: 10px;
        box-shadow: 0 3px 15px rgba(0,0,0,0.1);
    }
    
    .var-info-box {
        background: #e7f3ff;
        border: 1px solid #b3d7ff;
        border-radius: 8px;
        padding: 20px;
        color: #004085;
    }
    
    .var-info-box p {
        margin: 10px 0;
        line-height: 1.6;
    }
    
    .var-info-box code {
        background: rgba(0,0,0,0.1);
        padding: 2px 6px;
        border-radius: 4px;
        font-family: monospace;
    }
    </style>
    <?php
    
    // پردازش فرم POST (برای حذف)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
        if ($_POST['action'] === 'remove_referrer' && isset($_POST['referrer_id'])) {
            $referrer_id = intval($_POST['referrer_id']);
            global $wpdb;
            
            $deleted = $wpdb->delete(
                "{$wpdb->prefix}var_referrals",
                array(
                    'referred_id' => $user_id,
                    'referrer_id' => $referrer_id
                )
            );
            
            if ($deleted) {
                echo '<script>window.location.reload();</script>';
            }
        }
    }
    
    return ob_get_clean();
}
public function ajax_add_referrer_handler() {
    // بررسی ورود کاربر
    if (!is_user_logged_in()) {
        wp_send_json_error(array('message' => 'لطفاً وارد شوید.'));
    }
    
    // بررسی nonce
    if (!isset($_POST['_ajax_nonce']) || !wp_verify_nonce($_POST['_ajax_nonce'], 'var_add_referrer')) {
        wp_send_json_error(array('message' => 'خطای امنیتی.'));
    }
    
    $referred_id = get_current_user_id();
    $referrer_code = isset($_POST['referrer_code']) ? sanitize_text_field($_POST['referrer_code']) : '';
    
    if (empty($referrer_code)) {
        wp_send_json_error(array('message' => 'لطفاً کد معرف را وارد کنید.'));
    }
    
    // پیدا کردن کاربر معرف
    $referrer = $this->get_user_by_referral_code($referrer_code);
    
    if (!$referrer) {
        wp_send_json_error(array('message' => 'کاربری با این کد یافت نشد.'));
    }
    
    // اضافه کردن معرف
    $result = $this->add_referrer_to_user_unlimited($referred_id, $referrer->ID);
    
    if ($result['success']) {
        wp_send_json_success($result);
    } else {
        wp_send_json_error($result);
    }
}

public function ajax_nopriv_add_referrer_handler() {
    wp_send_json_error(array('message' => 'لطفاً وارد شوید.'));
}

/**
 * اضافه کردن یک معرف به کاربر - ساده
 */
public function add_referrer_to_user_simple($referred_id, $referrer_id) {
    global $wpdb;
    
    error_log("➕ اضافه کردن معرف: کاربر $referred_id ← معرف $referrer_id");
    
    // بررسی نکن کاربر معرف خودش باشد
    if ($referred_id == $referrer_id) {
        error_log("❌ کاربر نمی‌تواند معرف خودش باشد");
        return false;
    }
    
    // بررسی وجود کاربران
    $referred_user = get_user_by('id', $referred_id);
    $referrer_user = get_user_by('id', $referrer_id);
    
    if (!$referred_user || !$referrer_user) {
        error_log("❌ یکی از کاربران وجود ندارد");
        return false;
    }
    
    // بررسی نکن قبلاً این معرف ثبت شده
    $existing = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}var_referrals 
        WHERE referrer_id = %d AND referred_id = %d AND status = 'active'",
        $referrer_id, $referred_id
    ));
    
    if ($existing) {
        error_log("⚠️ این معرف قبلاً ثبت شده");
        return false;
    }
    
    // ثبت ساده
    $result = $wpdb->insert($wpdb->prefix . 'var_referrals', array(
        'referrer_id' => $referrer_id,
        'referred_id' => $referred_id,
        'referral_code' => (string) $referrer_id,
        'status' => 'active',
        'created_at' => current_time('mysql')
    ));
    
    if ($result) {
        error_log("✅ معرف با موفقیت اضافه شد");
        return true;
    }
    
    error_log("❌ خطا در ثبت معرف: " . $wpdb->last_error);
    return false;
}
public function shortcode_user_dashboard() {
    if (!is_user_logged_in()) {
        return $this->render_login_message();
    }
    
    $user_id = get_current_user_id();
    $user = wp_get_current_user();
    global $wpdb;
    
    // دریافت اطلاعات تکمیلی کاربر
    $user_extra_info = $this->get_user_extra_info($user_id);
    
    // دریافت اطلاعات کیف پول
    $wallet = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_wallets WHERE user_id = %d",
        $user_id
    ));
    
    $balance = $wallet ? floatval($wallet->balance) : 0;
    $total_earned = $wallet ? floatval($wallet->total_earned) : 0;
    $referral_earnings = $wallet && isset($wallet->referral_earnings) ? floatval($wallet->referral_earnings) : 0;
    
    // دریافت پلن فعلی کاربر از سیستم simple_plans
    $user_plan = $this->get_user_plan_simple($user_id);
    
    // دریافت آمار زیرمجموعه‌گیری
    $referral_stats = $this->get_user_referral_stats($user_id);
    
    // دریافت آخرین تراکنش‌ها
    $recent_transactions = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_transactions 
        WHERE user_id = %d 
        ORDER BY created_at DESC 
        LIMIT 5",
        $user_id
    ));
    
    // دریافت ویدیوهای اخیر تماشا شده
    $recent_videos = $wpdb->get_results($wpdb->prepare(
        "SELECT vv.*, v.title, v.reward, v.duration
         FROM {$wpdb->prefix}var_video_views vv
         LEFT JOIN {$wpdb->prefix}var_videos v ON vv.video_id = v.id
         WHERE vv.user_id = %d AND vv.is_completed = 1
         ORDER BY vv.created_at DESC 
         LIMIT 5",
        $user_id
    ));
    
    // تعداد ویدیوهای امروز
    $today = date('Y-m-d');
    $today_videos = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views 
        WHERE user_id = %d AND view_date = %s AND is_completed = 1",
        $user_id, $today
    ));
    
    // درآمد امروز
    $today_earnings = $wpdb->get_var($wpdb->prepare(
        "SELECT SUM(reward_earned) FROM {$wpdb->prefix}var_video_views 
        WHERE user_id = %d AND view_date = %s AND is_completed = 1",
        $user_id, $today
    )) ?: 0;
    
    // بررسی وضعیت اطلاعات تکمیلی
    $profile_complete = $this->check_profile_completion($user_extra_info);
    
    ob_start();
    ?>
    <div class="var-user-dashboard-clean">
        <!-- هدر دشبورد -->
        <div class="var-dashboard-header-clean">
            <div class="var-user-info-clean">
                <div class="var-user-avatar-clean">
                    <?php echo get_avatar($user_id, 80); ?>
                </div>
                <div class="var-user-details-clean">
                    <h2 class="var-user-greeting">سلام <?php echo esc_html($user->display_name ?: $user->user_login); ?> 👋</h2>
                    <p class="var-user-email-clean"><?php echo esc_html($user->user_email); ?></p>
                    <p class="var-registration-date-clean">
                        عضویت از: <?php echo date_i18n('j F Y', strtotime($user->user_registered)); ?>
                    </p>
                    
                    <?php if (!$profile_complete['complete']): ?>
                    <div class="var-profile-warning-clean">
                        <span class="var-warning-icon">⚠️</span>
                        <span class="var-warning-text">اطلاعات پروفایل شما ناقص است (<?php echo $profile_complete['percentage']; ?>% تکمیل)</span>
                        <button class="var-btn-clean var-btn-small-clean var-btn-warning-clean" id="var-show-profile-form">
                            تکمیل اطلاعات
                        </button>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <div class="var-quick-stats-clean">
                <div class="var-quick-stat-clean">
                    <div class="var-quick-stat-icon-clean">🎯</div>
                    <div class="var-quick-stat-content-clean">
                        <span class="var-quick-stat-value-clean"><?php echo number_format($today_videos); ?></span>
                        <span class="var-quick-stat-label-clean">ویدیوی امروز</span>
                    </div>
                </div>
                <div class="var-quick-stat-clean">
                    <div class="var-quick-stat-icon-clean">💰</div>
                    <div class="var-quick-stat-content-clean">
                        <span class="var-quick-stat-value-clean"><?php echo number_format($today_earnings); ?></span>
                        <span class="var-quick-stat-label-clean">درآمد امروز</span>
                    </div>
                </div>
                <div class="var-quick-stat-clean">
                    <div class="var-quick-stat-icon-clean">👥</div>
                    <div class="var-quick-stat-content-clean">
                        <span class="var-quick-stat-value-clean"><?php echo number_format($referral_stats['total_referrals']); ?></span>
                        <span class="var-quick-stat-label-clean">زیرمجموعه</span>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- فرم اطلاعات تکمیلی -->
        <div class="var-profile-form-section-clean" id="var-profile-form-section" 
             style="<?php echo $profile_complete['complete'] ? 'display:none;' : ''; ?>">
            <div class="var-section-header-clean">
                <h3 class="var-section-title-clean">📝 تکمیل اطلاعات پروفایل</h3>
                <button class="var-btn-clean var-btn-small-clean var-btn-secondary-clean" id="var-hide-profile-form">
                    ✕ بستن
                </button>
            </div>
            
            <div class="var-profile-form-container-clean">
                <form id="var-update-profile-form" class="var-profile-form-clean">
                    <div class="var-form-row-clean">
                        <div class="var-form-group-clean">
                            <label for="full_name" class="var-form-label-clean">نام و نام خانوادگی *</label>
                            <input type="text" id="full_name" name="full_name" 
                                   value="<?php echo esc_attr($user_extra_info['full_name'] ?? ''); ?>" 
                                   class="var-form-input-clean" required>
                            <small class="var-form-help-clean">نام کامل شما برای ارتباطات رسمی</small>
                        </div>
                        
                        <div class="var-form-group-clean">
                            <label for="phone_number" class="var-form-label-clean">شماره تلفن *</label>
                            <input type="tel" id="phone_number" name="phone_number" 
                                   value="<?php echo esc_attr($user_extra_info['phone_number'] ?? ''); ?>" 
                                   class="var-form-input-clean" required pattern="09[0-9]{9}">
                            <small class="var-form-help-clean">شماره همراه معتبر (مثال: 09123456789)</small>
                        </div>
                    </div>
                    
                    <div class="var-form-row-clean">
                        <div class="var-form-group-clean">
                            <label for="national_code" class="var-form-label-clean">کد ملی</label>
                            <input type="text" id="national_code" name="national_code" 
                                   value="<?php echo esc_attr($user_extra_info['national_code'] ?? ''); ?>" 
                                   class="var-form-input-clean" pattern="[0-9]{10}">
                            <small class="var-form-help-clean">کد ملی ۱۰ رقمی</small>
                        </div>
                        
                        <div class="var-form-group-clean">
                            <label for="birth_date" class="var-form-label-clean">تاریخ تولد</label>
                            <input type="date" id="birth_date" name="birth_date" 
                                   value="<?php echo esc_attr($user_extra_info['birth_date'] ?? ''); ?>"
                                   class="var-form-input-clean">
                            <small class="var-form-help-clean">تاریخ تولد به میلادی</small>
                        </div>
                    </div>
                    
                    <div class="var-form-group-clean">
                        <label for="address" class="var-form-label-clean">آدرس کامل</label>
                        <textarea id="address" name="address" rows="3" class="var-form-textarea-clean"><?php echo esc_textarea($user_extra_info['address'] ?? ''); ?></textarea>
                        <small class="var-form-help-clean">آدرس کامل پستی</small>
                    </div>
                    
                    <div class="var-form-row-clean">
                        <div class="var-form-group-clean">
                            <label for="bank_name" class="var-form-label-clean">نام بانک</label>
                            <select id="bank_name" name="bank_name" class="var-form-select-clean">
                                <option value="">انتخاب کنید</option>
                                <option value="ملی ایران" <?php selected($user_extra_info['bank_name'] ?? '', 'ملی ایران'); ?>>ملی ایران</option>
                                <option value="ملت" <?php selected($user_extra_info['bank_name'] ?? '', 'ملت'); ?>>ملت</option>
                                <option value="صادرات" <?php selected($user_extra_info['bank_name'] ?? '', 'صادرات'); ?>>صادرات</option>
                                <option value="تجارت" <?php selected($user_extra_info['bank_name'] ?? '', 'تجارت'); ?>>تجارت</option>
                                <option value="رفاه" <?php selected($user_extra_info['bank_name'] ?? '', 'رفاه'); ?>>رفاه</option>
                                <option value="سپه" <?php selected($user_extra_info['bank_name'] ?? '', 'سپه'); ?>>سپه</option>
                                <option value="پست بانک" <?php selected($user_extra_info['bank_name'] ?? '', 'پست بانک'); ?>>پست بانک</option>
                                <option value="دیگر" <?php selected($user_extra_info['bank_name'] ?? '', 'دیگر'); ?>>دیگر</option>
                            </select>
                        </div>
                        
                        <div class="var-form-group-clean">
                            <label for="card_number" class="var-form-label-clean">شماره کارت</label>
                            <input type="text" id="card_number" name="card_number" 
                                   value="<?php echo esc_attr($user_extra_info['card_number'] ?? ''); ?>"
                                   class="var-form-input-clean" pattern="[0-9]{16}">
                            <small class="var-form-help-clean">۱۶ رقم شماره کارت بانکی</small>
                        </div>
                        
                        <div class="var-form-group-clean">
                            <label for="shaba_number" class="var-form-label-clean">شماره شبا</label>
                            <input type="text" id="shaba_number" name="shaba_number" 
                                   value="<?php echo esc_attr($user_extra_info['shaba_number'] ?? ''); ?>"
                                   class="var-form-input-clean" pattern="IR[0-9]{24}">
                            <small class="var-form-help-clean">شماره شبا با IR شروع می‌شود</small>
                        </div>
                    </div>
                    
                    <div class="var-form-actions-clean">
                        <button type="submit" class="var-btn-clean var-btn-primary-clean">
                            💾 ذخیره اطلاعات
                        </button>
                        <button type="button" class="var-btn-clean var-btn-secondary-clean" id="var-cancel-profile">
                            ❌ انصراف
                        </button>
                    </div>
                    
                    <div id="var-profile-message"></div>
                </form>
                
                <div class="var-profile-info-clean">
                    <h4 class="var-info-title-clean">🎯 چرا باید اطلاعاتم را تکمیل کنم؟</h4>
                    <ul class="var-info-list-clean">
                        <li class="var-info-item-clean">✅ برای برداشت وجه از کیف پول</li>
                        <li class="var-info-item-clean">✅ دریافت پشتیبانی بهتر</li>
                        <li class="var-info-item-clean">✅ احراز هویت مطمئن‌تر</li>
                        <li class="var-info-item-clean">✅ دریافت هدایا و جوایز</li>
                        <li class="var-info-item-clean">✅ فعال‌سازی تمام امکانات سیستم</li>
                    </ul>
                    
                    <div class="var-profile-progress-clean">
                        <div class="var-progress-bar-clean">
                            <div class="var-progress-fill-clean" style="width: <?php echo $profile_complete['percentage']; ?>%"></div>
                        </div>
                        <div class="var-progress-text-clean">
                            <?php echo $profile_complete['percentage']; ?>% تکمیل
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- کارت‌های اصلی -->
        <div class="var-dashboard-cards-clean">
            <!-- کارت کیف پول -->
            <div class="var-dashboard-card-clean var-wallet-card-clean">
                <div class="var-card-header-clean">
                    <h3 class="var-card-title-clean">💰 کیف پول</h3>
                    <a href="<?php echo get_permalink(); ?>?page=wallet" class="var-card-action-clean">مشاهده کامل →</a>
                </div>
                <div class="var-card-body-clean">
                    <div class="var-wallet-balance-clean">
                        <span class="var-balance-label-clean">موجودی فعلی</span>
                        <span class="var-balance-amount-clean"><?php echo number_format($balance); ?> تومان</span>
                    </div>
                    <div class="var-wallet-stats-clean">
                        <div class="var-wallet-stat-clean">
                            <span class="var-wallet-stat-label-clean">کل درآمد</span>
                            <span class="var-wallet-stat-value-clean"><?php echo number_format($total_earned); ?> تومان</span>
                        </div>
                        <div class="var-wallet-stat-clean">
                            <span class="var-wallet-stat-label-clean">از زیرمجموعه</span>
                            <span class="var-wallet-stat-value-clean"><?php echo number_format($referral_earnings); ?> تومان</span>
                        </div>
                    </div>
                </div>
                <div class="var-card-footer-clean">
                    <a href="<?php echo get_permalink(); ?>?page=wallet&action=deposit" class="var-btn-clean var-btn-primary-clean">
                        📥 واریز وجه
                    </a>
                    <a href="<?php echo get_permalink(); ?>?page=wallet&action=withdraw" class="var-btn-clean var-btn-secondary-clean"
                       <?php echo !$profile_complete['complete'] ? 'disabled title="ابتدا اطلاعات پروفایل را تکمیل کنید"' : ''; ?>>
                        📤 برداشت وجه
                    </a>
                </div>
            </div>
            
            <!-- کارت پلن -->
            <div class="var-dashboard-card-clean var-plan-card-clean">
                <div class="var-card-header-clean">
                    <h3 class="var-card-title-clean">🏆 پلن فعلی</h3>
                    <a href="<?php echo get_permalink(); ?>?page=plans" class="var-card-action-clean">ارتقاء پلن →</a>
                </div>
                <div class="var-card-body-clean">
                    <div class="var-plan-info-clean">
                        <div class="var-plan-badge-clean var-plan-<?php echo $user_plan['plan_id']; ?>-clean">
                            <?php echo esc_html($user_plan['plan_name']); ?>
                        </div>
                        
                        <div class="var-plan-features-clean">
                            <div class="var-plan-feature-clean">
                                <span class="var-feature-icon-clean">🎬</span>
                                <span class="var-feature-text-clean">
                                    محدودیت روزانه: 
                                    <strong><?php echo $user_plan['daily_video_limit'] == 999 ? 'بدون محدودیت' : number_format($user_plan['daily_video_limit']) . ' ویدیو'; ?></strong>
                                </span>
                            </div>
                            <div class="var-plan-feature-clean">
                                <span class="var-feature-icon-clean">💰</span>
                                <span class="var-feature-text-clean">
                                    ضریب پاداش: 
                                    <strong><?php echo number_format($user_plan['video_reward_multiplier'], 1); ?>x</strong>
                                </span>
                            </div>
                            <div class="var-plan-feature-clean">
                                <span class="var-feature-icon-clean">👥</span>
                                <span class="var-feature-text-clean">
                                    پورسانت زیرمجموعه: 
                                    <strong><?php echo number_format($user_plan['referral_rate']); ?>%</strong>
                                </span>
                            </div>
                        </div>
                        
                        <?php if ($user_plan['plan_id'] !== 'free' && $user_plan['expire_date']): ?>
                        <div class="var-plan-expiry-clean">
                            <span class="var-expiry-icon-clean">⏰</span>
                            <span class="var-expiry-text-clean">
                                اعتبار تا: 
                                <strong><?php echo date_i18n('j F Y', strtotime($user_plan['expire_date'])); ?></strong>
                            </span>
                            <?php 
                            $days_left = floor((strtotime($user_plan['expire_date']) - current_time('timestamp')) / (60 * 60 * 24));
                            if ($days_left > 0): 
                            ?>
                                <span class="var-days-left-clean">
                                    <?php echo number_format($days_left); ?> روز باقی مانده
                                </span>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="var-card-footer-clean">
                    <?php if ($user_plan['plan_id'] === 'free'): ?>
                        <a href="<?php echo get_permalink(); ?>?page=plans" class="var-btn-clean var-btn-success-clean">
                            ⬆️ ارتقاء پلن
                        </a>
                    <?php else: ?>
                        <a href="<?php echo get_permalink(); ?>?page=plans" class="var-btn-clean var-btn-primary-clean">
                            🔄 تمدید پلن
                        </a>
                    <?php endif; ?>
                </div>
            </div>
            
            <!-- کارت زیرمجموعه -->
            <div class="var-dashboard-card-clean var-referral-card-clean">
                <div class="var-card-header-clean">
                    <h3 class="var-card-title-clean">👥 زیرمجموعه‌گیری</h3>
                    <a href="<?php echo get_permalink(); ?>?page=referral" class="var-card-action-clean">جزئیات →</a>
                </div>
                <div class="var-card-body-clean">
                    <div class="var-referral-stats-clean">
                        <div class="var-referral-stat-clean">
                            <span class="var-referral-stat-value-clean"><?php echo number_format($referral_stats['total_referrals']); ?></span>
                            <span class="var-referral-stat-label-clean">کل زیرمجموعه</span>
                        </div>
                        <div class="var-referral-stat-clean">
                            <span class="var-referral-stat-value-clean"><?php echo number_format($referral_stats['active_referrals']); ?></span>
                            <span class="var-referral-stat-label-clean">فعال</span>
                        </div>
                        <div class="var-referral-stat-clean">
                            <span class="var-referral-stat-value-clean"><?php echo number_format($referral_stats['total_earnings']); ?></span>
                            <span class="var-referral-stat-label-clean">درآمد کل</span>
                        </div>
                        <div class="var-referral-stat-clean">
                            <span class="var-referral-stat-value-clean"><?php echo number_format($referral_stats['today_earnings']); ?></span>
                            <span class="var-referral-stat-label-clean">امروز</span>
                        </div>
                    </div>
                    
                    <div class="var-referral-rate-clean">
                        <span class="var-rate-label-clean">نرخ پورسانت شما:</span>
                        <span class="var-rate-value-clean"><?php echo number_format($user_plan['referral_rate']); ?>%</span>
                    </div>
                    
                    <?php 
                    $referral_link = $this->generate_referral_link($user_id);
                    if ($referral_link): 
                    ?>
                    <div class="var-referral-link-clean">
                        <input type="text" value="<?php echo esc_url($referral_link); ?>" readonly 
                               id="var-dashboard-referral-link" class="var-referral-input-clean">
                        <button class="var-btn-clean var-btn-small-clean var-btn-success-clean var-copy-btn" 
                                data-clipboard-target="#var-dashboard-referral-link">
                            📋 کپی لینک
                        </button>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <!-- کارت اطلاعات کاربری -->
            <div class="var-dashboard-card-clean var-profile-card-clean">
                <div class="var-card-header-clean">
                    <h3 class="var-card-title-clean">👤 اطلاعات شخصی</h3>
                    <button class="var-btn-clean var-btn-small-clean var-btn-info-clean" id="var-edit-profile-btn">
                        ✏️ ویرایش
                    </button>
                </div>
                <div class="var-card-body-clean">
                    <div class="var-profile-details-clean">
                        <div class="var-profile-row-clean">
                            <span class="var-profile-label-clean">نام کامل:</span>
                            <span class="var-profile-value-clean"><?php echo !empty($user_extra_info['full_name']) ? esc_html($user_extra_info['full_name']) : '<span class="var-missing-clean">تعیین نشده</span>'; ?></span>
                        </div>
                        <div class="var-profile-row-clean">
                            <span class="var-profile-label-clean">شماره تلفن:</span>
                            <span class="var-profile-value-clean"><?php echo !empty($user_extra_info['phone_number']) ? esc_html($user_extra_info['phone_number']) : '<span class="var-missing-clean">تعیین نشده</span>'; ?></span>
                        </div>
                        <div class="var-profile-row-clean">
                            <span class="var-profile-label-clean">کد ملی:</span>
                            <span class="var-profile-value-clean"><?php echo !empty($user_extra_info['national_code']) ? esc_html($user_extra_info['national_code']) : '<span class="var-missing-clean">تعیین نشده</span>'; ?></span>
                        </div>
                        <div class="var-profile-row-clean">
                            <span class="var-profile-label-clean">تاریخ تولد:</span>
                            <span class="var-profile-value-clean">
                                <?php if (!empty($user_extra_info['birth_date'])): 
                                    echo date_i18n('j F Y', strtotime($user_extra_info['birth_date']));
                                else: ?>
                                    <span class="var-missing-clean">تعیین نشده</span>
                                <?php endif; ?>
                            </span>
                        </div>
                        <div class="var-profile-row-clean">
                            <span class="var-profile-label-clean">آدرس:</span>
                            <span class="var-profile-value-clean"><?php echo !empty($user_extra_info['address']) ? esc_html($user_extra_info['address']) : '<span class="var-missing-clean">تعیین نشده</span>'; ?></span>
                        </div>
                        <div class="var-profile-row-clean">
                            <span class="var-profile-label-clean">بانک:</span>
                            <span class="var-profile-value-clean"><?php echo !empty($user_extra_info['bank_name']) ? esc_html($user_extra_info['bank_name']) : '<span class="var-missing-clean">تعیین نشده</span>'; ?></span>
                        </div>
                        <div class="var-profile-row-clean">
                            <span class="var-profile-label-clean">شماره کارت:</span>
                            <span class="var-profile-value-clean"><?php echo !empty($user_extra_info['card_number']) ? esc_html($this->mask_card_number($user_extra_info['card_number'])) : '<span class="var-missing-clean">تعیین نشده</span>'; ?></span>
                        </div>
                        <div class="var-profile-row-clean">
                            <span class="var-profile-label-clean">شماره شبا:</span>
                            <span class="var-profile-value-clean"><?php echo !empty($user_extra_info['shaba_number']) ? esc_html($this->mask_shaba_number($user_extra_info['shaba_number'])) : '<span class="var-missing-clean">تعیین نشده</span>'; ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- سکشن ویدیوهای اخیر -->
        <div class="var-dashboard-section-clean">
            <div class="var-section-header-clean">
                <h3 class="var-section-title-clean">🎬 ویدیوهای اخیر</h3>
                <a href="<?php echo get_permalink(); ?>?page=videos" class="var-section-action-clean">تماشای ویدیوها →</a>
            </div>
            
            <div class="var-recent-videos-clean">
                <?php if (!empty($recent_videos)): ?>
                    <div class="var-videos-list-clean">
                        <?php foreach ($recent_videos as $video): ?>
                            <div class="var-video-item-clean">
                                <div class="var-video-info-clean">
                                    <h4 class="var-video-title-clean"><?php echo esc_html($video->title ?: 'ویدیو بدون عنوان'); ?></h4>
                                    <div class="var-video-meta-clean">
                                        <span class="var-video-date-clean">
                                            <?php echo date_i18n('j F Y - H:i', strtotime($video->created_at)); ?>
                                        </span>
                                        <span class="var-video-duration-clean">
                                            <?php echo gmdate("i:s", $video->watch_time ?: 0); ?> از <?php echo gmdate("i:s", $video->duration ?: 0); ?>
                                        </span>
                                    </div>
                                </div>
                                <div class="var-video-earning-clean">
                                    <span class="var-earning-amount-clean">+<?php echo number_format($video->reward_earned); ?></span>
                                    <span class="var-earning-label-clean">تومان</span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="var-empty-state-clean">
                        <div class="var-empty-icon-clean">🎬</div>
                        <p class="var-empty-message-clean">هنوز ویدیویی تماشا نکرده‌اید</p>
                        <a href="<?php echo get_permalink(); ?>?page=videos" class="var-btn-clean var-btn-primary-clean">
                            شروع تماشای ویدیو
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- سکشن تراکنش‌های اخیر -->
        <div class="var-dashboard-section-clean">
            <div class="var-section-header-clean">
                <h3 class="var-section-title-clean">💸 تراکنش‌های اخیر</h3>
                <a href="<?php echo get_permalink(); ?>?page=wallet&tab=transactions" class="var-section-action-clean">تاریخچه کامل →</a>
            </div>
            
            <div class="var-recent-transactions-clean">
                <?php if (!empty($recent_transactions)): ?>
                    <div class="var-transactions-list-clean">
                        <?php foreach ($recent_transactions as $transaction): ?>
                            <div class="var-transaction-item-clean var-transaction-<?php echo $transaction->type; ?>-clean">
                                <div class="var-transaction-icon-clean">
                                    <?php 
                                    $icons = [
                                        'credit' => '💰',
                                        'debit' => '💳',
                                        'deposit' => '📥',
                                        'referral' => '👥'
                                    ];
                                    echo $icons[$transaction->type] ?? '📄';
                                    ?>
                                </div>
                                <div class="var-transaction-info-clean">
                                    <h4 class="var-transaction-title-clean">
                                        <?php echo esc_html($transaction->description); ?>
                                    </h4>
                                    <div class="var-transaction-meta-clean">
                                        <span class="var-transaction-date-clean">
                                            <?php echo date_i18n('j F Y - H:i', strtotime($transaction->created_at)); ?>
                                        </span>
                                        <span class="var-transaction-status-clean var-status-<?php echo $transaction->status; ?>-clean">
                                            <?php 
                                            $status_text = [
                                                'completed' => 'تکمیل شده',
                                                'pending' => 'در انتظار',
                                                'failed' => 'ناموفق'
                                            ];
                                            echo $status_text[$transaction->status] ?? $transaction->status;
                                            ?>
                                        </span>
                                    </div>
                                </div>
                                <div class="var-transaction-amount-clean <?php echo in_array($transaction->type, ['credit', 'deposit', 'referral']) ? 'var-amount-positive-clean' : 'var-amount-negative-clean'; ?>">
                                    <?php echo in_array($transaction->type, ['credit', 'deposit', 'referral']) ? '+' : '-'; ?>
                                    <?php echo number_format($transaction->amount); ?> تومان
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="var-empty-state-clean">
                        <div class="var-empty-icon-clean">💰</div>
                        <p class="var-empty-message-clean">هنوز تراکنشی ثبت نشده</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- لینک‌های سریع -->
        <div class="var-quick-links-clean">
            <h3 class="var-quick-links-title-clean">دسترسی سریع</h3>
            <div class="var-links-grid-clean">
                <a href="<?php echo get_permalink(); ?>?page=videos" class="var-quick-link-clean">
                    <span class="var-link-icon-clean">🎬</span>
                    <span class="var-link-text-clean">تماشای ویدیوها</span>
                    <span class="var-link-arrow-clean">→</span>
                </a>
                <a href="<?php echo get_permalink(); ?>?page=wallet" class="var-quick-link-clean">
                    <span class="var-link-icon-clean">💰</span>
                    <span class="var-link-text-clean">کیف پول من</span>
                    <span class="var-link-arrow-clean">→</span>
                </a>
                <a href="<?php echo get_permalink(); ?>?page=referral" class="var-quick-link-clean">
                    <span class="var-link-icon-clean">👥</span>
                    <span class="var-link-text-clean">سیستم زیرمجموعه</span>
                    <span class="var-link-arrow-clean">→</span>
                </a>
                <a href="<?php echo get_permalink(); ?>?page=plans" class="var-quick-link-clean">
                    <span class="var-link-icon-clean">🏆</span>
                    <span class="var-link-text-clean">خرید پلن</span>
                    <span class="var-link-arrow-clean">→</span>
                </a>
                <a href="<?php echo wp_logout_url(home_url()); ?>" class="var-quick-link-clean var-link-logout-clean">
                    <span class="var-link-icon-clean">🚪</span>
                    <span class="var-link-text-clean">خروج از حساب</span>
                    <span class="var-link-arrow-clean">→</span>
                </a>
            </div>
        </div>
    </div>
    
    <style>
    /* استایل اصلی - بدون تداخل */
    .var-user-dashboard-clean {
        padding: 20px;
        max-width: 1200px;
        margin: 0 auto;
        font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
        line-height: 1.6;
        color: #333;
        background: #f8f9fa;
        border-radius: 12px;
    }
    
    /* هدر دشبورد */
    .var-dashboard-header-clean {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border-radius: 16px;
        padding: 30px;
        color: white;
        margin-bottom: 30px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 30px;
        box-shadow: 0 8px 32px rgba(102, 126, 234, 0.2);
    }
    
    .var-user-info-clean {
        display: flex;
        align-items: center;
        gap: 25px;
        flex: 1;
        min-width: 300px;
    }
    
    .var-user-avatar-clean img {
        width: 90px;
        height: 90px;
        border-radius: 50%;
        border: 4px solid rgba(255, 255, 255, 0.3);
        box-shadow: 0 4px 15px rgba(0, 0, 0, 0.2);
    }
    
    .var-user-details-clean {
        flex: 1;
    }
    
    .var-user-greeting {
        margin: 0 0 10px 0;
        font-size: 28px;
        font-weight: 800;
        color: white;
        line-height: 1.2;
    }
    
    .var-user-email-clean {
        margin: 0 0 8px 0;
        opacity: 0.95;
        font-size: 16px;
        font-weight: 500;
    }
    
    .var-registration-date-clean {
        margin: 0;
        font-size: 14px;
        opacity: 0.85;
        font-weight: 400;
    }
    
    .var-profile-warning-clean {
        background: rgba(255, 255, 255, 0.2);
        border: 2px dashed rgba(255, 255, 255, 0.4);
        border-radius: 10px;
        padding: 12px 18px;
        margin-top: 15px;
        display: flex;
        align-items: center;
        gap: 12px;
        color: white;
        font-size: 14px;
        font-weight: 600;
        backdrop-filter: blur(10px);
    }
    
    .var-warning-icon {
        font-size: 20px;
        opacity: 0.9;
    }
    
    .var-warning-text {
        flex: 1;
    }
    
    .var-quick-stats-clean {
        display: flex;
        gap: 20px;
        flex-wrap: wrap;
        justify-content: flex-end;
    }
    
    .var-quick-stat-clean {
        background: rgba(255, 255, 255, 0.15);
        border-radius: 14px;
        padding: 18px 22px;
        display: flex;
        align-items: center;
        gap: 15px;
        min-width: 160px;
        backdrop-filter: blur(12px);
        border: 1px solid rgba(255, 255, 255, 0.2);
        transition: all 0.3s ease;
    }
    
    .var-quick-stat-clean:hover {
        background: rgba(255, 255, 255, 0.25);
        transform: translateY(-3px);
    }
    
    .var-quick-stat-icon-clean {
        font-size: 28px;
        width: 50px;
        height: 50px;
        display: flex;
        align-items: center;
        justify-content: center;
        background: rgba(255, 255, 255, 0.25);
        border-radius: 12px;
        flex-shrink: 0;
    }
    
    .var-quick-stat-content-clean {
        display: flex;
        flex-direction: column;
    }
    
    .var-quick-stat-value-clean {
        font-size: 26px;
        font-weight: 800;
        color: white;
        line-height: 1;
        margin-bottom: 6px;
    }
    
    .var-quick-stat-label-clean {
        font-size: 13px;
        opacity: 0.9;
        font-weight: 500;
        letter-spacing: 0.5px;
    }
    
    /* فرم اطلاعات تکمیلی */
    .var-profile-form-section-clean {
        background: linear-gradient(135deg, #ffffff 0%, #f8f9fa 100%);
        border-radius: 16px;
        padding: 30px;
        margin-bottom: 30px;
        border: 2px solid #e3e6f0;
        box-shadow: 0 6px 25px rgba(0, 0, 0, 0.08);
    }
    
    .var-section-header-clean {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 25px;
        padding-bottom: 20px;
        border-bottom: 2px solid #edf2f7;
    }
    
    .var-section-title-clean {
        margin: 0;
        font-size: 22px;
        color: #2d3748;
        font-weight: 700;
        display: flex;
        align-items: center;
        gap: 10px;
    }
    
    .var-section-action-clean {
        color: #667eea;
        text-decoration: none;
        font-weight: 600;
        font-size: 14px;
        transition: all 0.3s ease;
    }
    
    .var-section-action-clean:hover {
        color: #764ba2;
    }
    
    .var-profile-form-container-clean {
        display: grid;
        grid-template-columns: 1.8fr 1fr;
        gap: 35px;
    }
    
    @media (max-width: 992px) {
        .var-profile-form-container-clean {
            grid-template-columns: 1fr;
        }
    }
    
    .var-profile-form-clean {
        background: white;
        padding: 28px;
        border-radius: 14px;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.06);
    }
    
    .var-form-row-clean {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
        gap: 25px;
        margin-bottom: 25px;
    }
    
    .var-form-group-clean {
        margin-bottom: 22px;
    }
    
    .var-form-label-clean {
        display: block;
        margin-bottom: 10px;
        font-weight: 600;
        color: #4a5568;
        font-size: 15px;
    }
    
    .var-form-input-clean,
    .var-form-select-clean,
    .var-form-textarea-clean {
        width: 100%;
        padding: 14px 16px;
        border: 2px solid #e2e8f0;
        border-radius: 10px;
        font-size: 15px;
        transition: all 0.3s ease;
        box-sizing: border-box;
        background: #f8fafc;
        font-family: inherit;
    }
    
    .var-form-input-clean:focus,
    .var-form-select-clean:focus,
    .var-form-textarea-clean:focus {
        border-color: #667eea;
        outline: none;
        box-shadow: 0 0 0 4px rgba(102, 126, 234, 0.15);
        background: white;
    }
    
    .var-form-textarea-clean {
        min-height: 110px;
        resize: vertical;
    }
    
    .var-form-help-clean {
        display: block;
        margin-top: 8px;
        color: #718096;
        font-size: 13px;
        line-height: 1.4;
    }
    
    .var-form-actions-clean {
        display: flex;
        gap: 15px;
        margin-top: 35px;
        padding-top: 25px;
        border-top: 2px solid #edf2f7;
    }
    
    /* دکمه‌ها */
    .var-btn-clean {
        padding: 14px 28px;
        border: none;
        border-radius: 10px;
        font-size: 15px;
        font-weight: 600;
        cursor: pointer;
        text-decoration: none;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 10px;
        transition: all 0.3s ease;
        font-family: inherit;
        line-height: 1;
    }
    
    .var-btn-small-clean {
        padding: 10px 18px;
        font-size: 14px;
    }
    
    .var-btn-primary-clean {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
        box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
    }
    
    .var-btn-secondary-clean {
        background: #6c757d;
        color: white;
        box-shadow: 0 4px 10px rgba(108, 117, 125, 0.2);
    }
    
    .var-btn-success-clean {
        background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
        color: white;
        box-shadow: 0 4px 15px rgba(40, 167, 69, 0.3);
    }
    
    .var-btn-warning-clean {
        background: linear-gradient(135deg, #ffc107 0%, #fd7e14 100%);
        color: #212529;
        box-shadow: 0 4px 15px rgba(255, 193, 7, 0.3);
    }
    
    .var-btn-info-clean {
        background: linear-gradient(135deg, #17a2b8 0%, #138496 100%);
        color: white;
        box-shadow: 0 4px 15px rgba(23, 162, 184, 0.3);
    }
    
    .var-btn-clean:hover:not(:disabled) {
        transform: translateY(-3px);
        box-shadow: 0 8px 25px rgba(0, 0, 0, 0.2);
    }
    
    .var-btn-clean:disabled {
        opacity: 0.6;
        cursor: not-allowed;
        transform: none !important;
        box-shadow: none !important;
    }
    
    /* کارت‌ها */
    .var-dashboard-cards-clean {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(380px, 1fr));
        gap: 25px;
        margin-bottom: 35px;
    }
    
    @media (max-width: 768px) {
        .var-dashboard-cards-clean {
            grid-template-columns: 1fr;
        }
    }
    
    .var-dashboard-card-clean {
        background: white;
        border-radius: 16px;
        padding: 28px;
        box-shadow: 0 6px 25px rgba(0, 0, 0, 0.08);
        border: 1px solid #e9ecef;
        transition: all 0.3s ease;
        display: flex;
        flex-direction: column;
    }
    
    .var-dashboard-card-clean:hover {
        transform: translateY(-5px);
        box-shadow: 0 12px 35px rgba(0, 0, 0, 0.12);
    }
    
    .var-card-header-clean {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 22px;
        padding-bottom: 18px;
        border-bottom: 2px solid #f8f9fa;
    }
    
    .var-card-title-clean {
        margin: 0;
        font-size: 20px;
        color: #333;
        font-weight: 700;
        display: flex;
        align-items: center;
        gap: 10px;
    }
    
    .var-card-action-clean {
        color: #667eea;
        text-decoration: none;
        font-weight: 600;
        font-size: 14px;
        transition: all 0.3s ease;
    }
    
    .var-card-action-clean:hover {
        color: #764ba2;
    }
    
    .var-card-body-clean {
        flex: 1;
    }
    
    .var-card-footer-clean {
        display: flex;
        gap: 12px;
        margin-top: 25px;
        padding-top: 20px;
        border-top: 2px solid #f8f9fa;
    }
    
    /* کارت کیف پول */
    .var-wallet-balance-clean {
        text-align: center;
        margin-bottom: 30px;
        padding: 25px;
        background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
        border-radius: 14px;
    }
    
    .var-balance-label-clean {
        display: block;
        font-size: 15px;
        color: #6c757d;
        margin-bottom: 12px;
        font-weight: 600;
    }
    
    .var-balance-amount-clean {
        display: block;
        font-size: 40px;
        font-weight: 800;
        color: #28a745;
        line-height: 1;
    }
    
    .var-wallet-stats-clean {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 18px;
        margin-bottom: 20px;
    }
    
    .var-wallet-stat-clean {
        text-align: center;
        padding: 18px;
        background: #f8f9fa;
        border-radius: 12px;
        transition: all 0.3s ease;
    }
    
    .var-wallet-stat-clean:hover {
        background: #e9ecef;
    }
    
    .var-wallet-stat-label-clean {
        display: block;
        font-size: 13px;
        color: #6c757d;
        margin-bottom: 8px;
        font-weight: 600;
    }
    
    .var-wallet-stat-value-clean {
        display: block;
        font-size: 20px;
        color: #333;
        font-weight: 700;
    }
    
    /* کارت پلن */
    .var-plan-badge-clean {
        display: inline-block;
        padding: 10px 20px;
        border-radius: 20px;
        font-weight: 800;
        font-size: 15px;
        margin-bottom: 25px;
        letter-spacing: 0.5px;
        text-transform: uppercase;
    }
    
    .var-plan-free-clean {
        background: linear-gradient(135deg, #6c757d 0%, #495057 100%);
        color: white;
    }
    
    .var-plan-basic-clean {
        background: linear-gradient(135deg, #17a2b8 0%, #138496 100%);
        color: white;
    }
    
    .var-plan-pro-clean {
        background: linear-gradient(135deg, #007bff 0%, #0056b3 100%);
        color: white;
    }
    
    .var-plan-vip-clean {
        background: linear-gradient(135deg, #ffc107 0%, #fd7e14 100%);
        color: #212529;
    }
    
    .var-plan-features-clean {
        margin-bottom: 25px;
    }
    
    .var-plan-feature-clean {
        display: flex;
        align-items: center;
        gap: 15px;
        margin-bottom: 15px;
        padding: 14px;
        background: #f8f9fa;
        border-radius: 12px;
        transition: all 0.3s ease;
    }
    
    .var-plan-feature-clean:hover {
        background: #e9ecef;
    }
    
    .var-feature-icon-clean {
        font-size: 20px;
        width: 42px;
        height: 42px;
        display: flex;
        align-items: center;
        justify-content: center;
        background: white;
        border-radius: 10px;
        flex-shrink: 0;
    }
    
    .var-feature-text-clean {
        flex: 1;
        font-size: 15px;
        color: #555;
    }
    
    .var-feature-text-clean strong {
        color: #333;
        font-weight: 700;
    }
    
    .var-plan-expiry-clean {
        display: flex;
        align-items: center;
        gap: 15px;
        padding: 18px;
        background: #fff3cd;
        border: 1px solid #ffeaa7;
        border-radius: 12px;
        color: #856404;
        margin-top: 20px;
    }
    
    .var-expiry-icon-clean {
        font-size: 22px;
    }
    
    .var-expiry-text-clean {
        flex: 1;
        font-size: 15px;
        font-weight: 600;
    }
    
    .var-expiry-text-clean strong {
        color: #856404;
    }
    
    .var-days-left-clean {
        background: #856404;
        color: white;
        padding: 6px 14px;
        border-radius: 20px;
        font-size: 13px;
        font-weight: 700;
    }
    
    /* کارت زیرمجموعه */
    .var-referral-stats-clean {
        display: grid;
        grid-template-columns: repeat(4, 1fr);
        gap: 12px;
        margin-bottom: 25px;
    }
    
    .var-referral-stat-clean {
        text-align: center;
        padding: 15px;
        background: #f8f9fa;
        border-radius: 12px;
        transition: all 0.3s ease;
    }
    
    .var-referral-stat-clean:hover {
        background: #e9ecef;
    }
    
    .var-referral-stat-value-clean {
        display: block;
        font-size: 20px;
        color: #333;
        font-weight: 800;
        margin-bottom: 5px;
    }
    
    .var-referral-stat-label-clean {
        display: block;
        font-size: 12px;
        color: #6c757d;
        font-weight: 600;
    }
    
    .var-referral-rate-clean {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 15px 18px;
        background: linear-gradient(135deg, #e7f3ff 0%, #d1ecf1 100%);
        border-radius: 12px;
        margin-bottom: 22px;
        border: 2px solid #cce5ff;
    }
    
    .var-rate-label-clean {
        font-size: 15px;
        color: #004085;
        font-weight: 600;
    }
    
    .var-rate-value-clean {
        font-size: 24px;
        font-weight: 800;
        color: #004085;
    }
    
    .var-referral-link-clean {
        display: flex;
        gap: 12px;
        margin-top: 20px;
    }
    
    .var-referral-input-clean {
        flex: 1;
        padding: 14px 18px;
        border: 2px solid #dee2e6;
        border-radius: 10px;
        font-size: 15px;
        background: #f8f9fa;
        font-family: 'Courier New', monospace;
        letter-spacing: 0.5px;
    }
    
    /* کارت اطلاعات شخصی */
    .var-profile-details-clean {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
        gap: 18px;
    }
    
    .var-profile-row-clean {
        display: flex;
        justify-content: space-between;
        padding: 14px 0;
        border-bottom: 1px solid #f0f0f0;
    }
    
    .var-profile-row-clean:last-child {
        border-bottom: none;
    }
    
    .var-profile-label-clean {
        font-weight: 600;
        color: #666;
        font-size: 15px;
        flex-shrink: 0;
    }
    
    .var-profile-value-clean {
        color: #333;
        font-size: 15px;
        text-align: left;
        max-width: 200px;
        word-break: break-word;
        margin-right: 15px;
    }
    
    .var-missing-clean {
        color: #dc3545;
        font-style: italic;
        font-size: 14px;
    }
    
    /* سکشن‌ها */
    .var-dashboard-section-clean {
        background: white;
        border-radius: 16px;
        padding: 30px;
        margin-bottom: 30px;
        box-shadow: 0 6px 25px rgba(0, 0, 0, 0.08);
    }
    
    /* ویدیوهای اخیر */
    .var-videos-list-clean {
        display: flex;
        flex-direction: column;
        gap: 15px;
    }
    
    .var-video-item-clean {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 18px;
        background: #f8f9fa;
        border-radius: 14px;
        transition: all 0.3s ease;
    }
    
    .var-video-item-clean:hover {
        background: #e9ecef;
        transform: translateX(5px);
    }
    
    .var-video-info-clean {
        flex: 1;
    }
    
    .var-video-title-clean {
        margin: 0 0 10px 0;
        font-size: 16px;
        font-weight: 700;
        color: #333;
    }
    
    .var-video-meta-clean {
        display: flex;
        gap: 20px;
    }
    
    .var-video-date-clean,
    .var-video-duration-clean {
        font-size: 14px;
        color: #6c757d;
        font-weight: 500;
    }
    
    .var-video-earning-clean {
        text-align: right;
        padding-right: 20px;
        border-right: 2px solid #dee2e6;
    }
    
    .var-earning-amount-clean {
        display: block;
        font-size: 22px;
        font-weight: 800;
        color: #28a745;
        line-height: 1;
    }
    
    .var-earning-label-clean {
        font-size: 13px;
        color: #6c757d;
        font-weight: 600;
    }
    
    /* تراکنش‌های اخیر */
    .var-transactions-list-clean {
        display: flex;
        flex-direction: column;
        gap: 15px;
    }
    
    .var-transaction-item-clean {
        display: flex;
        align-items: center;
        gap: 18px;
        padding: 18px;
        background: #f8f9fa;
        border-radius: 14px;
        transition: all 0.3s ease;
    }
    
    .var-transaction-item-clean:hover {
        background: #e9ecef;
    }
    
    .var-transaction-icon-clean {
        font-size: 28px;
        width: 60px;
        height: 60px;
        display: flex;
        align-items: center;
        justify-content: center;
        background: white;
        border-radius: 14px;
        flex-shrink: 0;
    }
    
    .var-transaction-info-clean {
        flex: 1;
    }
    
    .var-transaction-title-clean {
        margin: 0 0 8px 0;
        font-size: 16px;
        font-weight: 700;
        color: #333;
        line-height: 1.4;
    }
    
    .var-transaction-meta-clean {
        display: flex;
        gap: 15px;
        align-items: center;
        flex-wrap: wrap;
    }
    
    .var-transaction-date-clean {
        font-size: 14px;
        color: #6c757d;
        font-weight: 500;
    }
    
    .var-transaction-status-clean {
        padding: 5px 12px;
        border-radius: 6px;
        font-size: 12px;
        font-weight: 700;
        letter-spacing: 0.5px;
    }
    
    .var-status-completed-clean {
        background: #d4edda;
        color: #155724;
    }
    
    .var-status-pending-clean {
        background: #fff3cd;
        color: #856404;
    }
    
    .var-status-failed-clean {
        background: #f8d7da;
        color: #721c24;
    }
    
    .var-transaction-amount-clean {
        font-size: 18px;
        font-weight: 800;
        padding-right: 20px;
        border-right: 2px solid #dee2e6;
        white-space: nowrap;
    }
    
    .var-amount-positive-clean {
        color: #28a745;
    }
    
    .var-amount-negative-clean {
        color: #dc3545;
    }
    
    /* لینک‌های سریع */
    .var-quick-links-clean {
        background: white;
        border-radius: 16px;
        padding: 30px;
        box-shadow: 0 6px 25px rgba(0, 0, 0, 0.08);
    }
    
    .var-quick-links-title-clean {
        margin: 0 0 25px 0;
        font-size: 22px;
        color: #333;
        font-weight: 700;
    }
    
    .var-links-grid-clean {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
        gap: 18px;
    }
    
    .var-quick-link-clean {
        display: flex;
        align-items: center;
        gap: 15px;
        padding: 20px;
        background: #f8f9fa;
        border-radius: 14px;
        text-decoration: none;
        color: #333;
        transition: all 0.3s ease;
        border: 2px solid transparent;
    }
    
    .var-quick-link-clean:hover {
        background: white;
        border-color: #667eea;
        transform: translateY(-3px) translateX(5px);
        box-shadow: 0 8px 20px rgba(102, 126, 234, 0.15);
        color: #667eea;
    }
    
    .var-link-icon-clean {
        font-size: 24px;
        width: 50px;
        height: 50px;
        display: flex;
        align-items: center;
        justify-content: center;
        background: white;
        border-radius: 12px;
        transition: all 0.3s ease;
    }
    
    .var-quick-link-clean:hover .var-link-icon-clean {
        background: #667eea;
        color: white;
    }
    
    .var-link-text-clean {
        flex: 1;
        font-size: 16px;
        font-weight: 600;
    }
    
    .var-link-arrow-clean {
        font-size: 20px;
        opacity: 0.7;
        transition: all 0.3s ease;
    }
    
    .var-quick-link-clean:hover .var-link-arrow-clean {
        opacity: 1;
        transform: translateX(5px);
    }
    
    .var-link-logout-clean {
        color: #dc3545;
    }
    
    .var-link-logout-clean:hover {
        border-color: #dc3545;
        color: #dc3545;
    }
    
    .var-link-logout-clean:hover .var-link-icon-clean {
        background: #dc3545;
        color: white;
    }
    
    /* اطلاعات جانبی فرم */
    .var-profile-info-clean {
        background: white;
        padding: 28px;
        border-radius: 14px;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.06);
        align-self: start;
    }
    
    .var-info-title-clean {
        margin: 0 0 20px 0;
        font-size: 20px;
        color: #2d3748;
        font-weight: 700;
        line-height: 1.3;
    }
    
    .var-info-list-clean {
        margin: 0 0 30px 0;
        padding: 0;
        list-style: none;
    }
    
    .var-info-item-clean {
        padding: 12px 0;
        color: #4a5568;
        font-size: 15px;
        font-weight: 500;
        border-bottom: 1px solid #edf2f7;
        display: flex;
        align-items: center;
        gap: 10px;
    }
    
    .var-info-item-clean:last-child {
        border-bottom: none;
    }
    
    .var-profile-progress-clean {
        margin-top: 25px;
    }
    
    .var-progress-bar-clean {
        height: 14px;
        background: #e2e8f0;
        border-radius: 7px;
        overflow: hidden;
        margin-bottom: 10px;
    }
    
    .var-progress-fill-clean {
        height: 100%;
        background: linear-gradient(90deg, #28a745 0%, #20c997 100%);
        border-radius: 7px;
        transition: width 1s ease-in-out;
    }
    
    .var-progress-text-clean {
        text-align: center;
        font-size: 15px;
        color: #4a5568;
        font-weight: 700;
    }
    
    /* حالت خالی */
    .var-empty-state-clean {
        text-align: center;
        padding: 50px 20px;
        color: #6c757d;
    }
    
    .var-empty-icon-clean {
        font-size: 60px;
        margin-bottom: 20px;
        opacity: 0.5;
    }
    
    .var-empty-message-clean {
        font-size: 18px;
        margin-bottom: 25px;
        font-weight: 500;
    }
    
    /* پیام‌ها */
    #var-profile-message {
        margin-top: 25px;
    }
    
    .var-message {
        padding: 18px;
        border-radius: 10px;
        margin-bottom: 20px;
        font-weight: 500;
        line-height: 1.5;
    }
    
    .var-message-success {
        background: #d4edda;
        color: #155724;
        border: 2px solid #c3e6cb;
    }
    
    .var-message-error {
        background: #f8d7da;
        color: #721c24;
        border: 2px solid #f5c6cb;
    }
    
    /* ریسپانسیو */
    @media (max-width: 768px) {
        .var-dashboard-header-clean {
            flex-direction: column;
            text-align: center;
            padding: 25px 20px;
        }
        
        .var-user-info-clean {
            flex-direction: column;
            text-align: center;
            min-width: auto;
        }
        
        .var-quick-stats-clean {
            justify-content: center;
            width: 100%;
        }
        
        .var-quick-stat-clean {
            min-width: 140px;
            flex: 1;
        }
        
        .var-dashboard-cards-clean {
            grid-template-columns: 1fr;
        }
        
        .var-profile-details-clean {
            grid-template-columns: 1fr;
        }
        
        .var-links-grid-clean {
            grid-template-columns: 1fr;
        }
        
        .var-referral-stats-clean {
            grid-template-columns: repeat(2, 1fr);
        }
        
        .var-form-row-clean {
            grid-template-columns: 1fr;
        }
        
        .var-wallet-stats-clean {
            grid-template-columns: 1fr;
        }
        
        .var-video-item-clean,
        .var-transaction-item-clean {
            flex-direction: column;
            text-align: center;
            gap: 15px;
        }
        
        .var-video-earning-clean,
        .var-transaction-amount-clean {
            border: none;
            border-top: 2px solid #dee2e6;
            padding: 15px 0 0 0;
            width: 100%;
            text-align: center;
        }
    }
    
    @media (max-width: 480px) {
        .var-quick-stats-clean {
            flex-direction: column;
        }
        
        .var-quick-stat-clean {
            width: 100%;
        }
        
        .var-card-footer-clean {
            flex-direction: column;
        }
        
        .var-form-actions-clean {
            flex-direction: column;
        }
        
        .var-referral-link-clean {
            flex-direction: column;
        }
        
        .var-profile-row-clean {
            flex-direction: column;
            gap: 5px;
            text-align: center;
        }
        
        .var-profile-value-clean {
            max-width: none;
            margin-right: 0;
        }
    }
    </style>
    
    <script>
    jQuery(document).ready(function($) {
        // نمایش/مخفی کردن فرم اطلاعات تکمیلی
        $('#var-show-profile-form').on('click', function() {
            $('#var-profile-form-section').slideDown();
            $('html, body').animate({
                scrollTop: $('#var-profile-form-section').offset().top - 80
            }, 400);
        });
        
        $('#var-hide-profile-form').on('click', function() {
            $('#var-profile-form-section').slideUp();
        });
        
        $('#var-cancel-profile').on('click', function() {
            $('#var-profile-form-section').slideUp();
        });
        
        $('#var-edit-profile-btn').on('click', function() {
            $('#var-profile-form-section').slideDown();
            $('html, body').animate({
                scrollTop: $('#var-profile-form-section').offset().top - 80
            }, 400);
        });
        
        // ارسال فرم اطلاعات تکمیلی
        $('#var-update-profile-form').on('submit', function(e) {
            e.preventDefault();
            
            var form = $(this);
            var formData = form.serialize();
            formData += '&action=var_update_profile&nonce=' + var_ajax.nonce;
            
            var submitBtn = form.find('button[type="submit"]');
            var originalText = submitBtn.html();
            var messageDiv = $('#var-profile-message');
            
            submitBtn.prop('disabled', true).html('⏳ در حال ذخیره...');
            messageDiv.html('');
            
            // اعتبارسنجی اولیه
            var fullName = $('#full_name').val().trim();
            var phoneNumber = $('#phone_number').val().trim();
            
            if (!fullName) {
                messageDiv.html(
                    '<div class="var-message var-message-error">' + 
                    'لطفا نام و نام خانوادگی را وارد کنید.' + 
                    '</div>'
                );
                submitBtn.prop('disabled', false).html(originalText);
                return;
            }
            
            if (!phoneNumber || !phoneNumber.match(/^09[0-9]{9}$/)) {
                messageDiv.html(
                    '<div class="var-message var-message-error">' + 
                    'لطفا شماره تلفن معتبر وارد کنید (مثال: 09123456789).' + 
                    '</div>'
                );
                submitBtn.prop('disabled', false).html(originalText);
                return;
            }
            
            $.ajax({
                url: var_ajax.ajax_url,
                type: 'POST',
                data: formData,
                success: function(response) {
                    if (response.success) {
                        messageDiv.html(
                            '<div class="var-message var-message-success">' + 
                            '✅ ' + response.data.message + 
                            '</div>'
                        );
                        
                        // به‌روزرسانی صفحه بعد از 2 ثانیه
                        setTimeout(function() {
                            location.reload();
                        }, 2000);
                        
                    } else {
                        messageDiv.html(
                            '<div class="var-message var-message-error">' + 
                            '❌ ' + (response.data ? response.data.message : 'خطا در ذخیره اطلاعات') + 
                            '</div>'
                        );
                    }
                },
                error: function(xhr, status, error) {
                    messageDiv.html(
                        '<div class="var-message var-message-error">' + 
                        '❌ خطا در ارتباط با سرور. لطفا مجددا تلاش کنید.' + 
                        '</div>'
                    );
                },
                complete: function() {
                    submitBtn.prop('disabled', false).html(originalText);
                }
            });
        });
        
        // کپی لینک زیرمجموعه
        $('.var-copy-btn').on('click', function() {
            var target = $(this).data('clipboard-target');
            var input = $(target);
            input.select();
            document.execCommand('copy');
            
            var originalText = $(this).text();
            $(this).text('✅ کپی شد!');
            
            setTimeout(function() {
                $('.var-copy-btn').text(originalText);
            }, 2000);
        });
        
        // استفاده از Clipboard.js اگر موجود باشد
        if (typeof ClipboardJS !== 'undefined') {
            new ClipboardJS('.var-copy-btn');
        }
        
        // به‌روزرسانی خودکار اطلاعات
        function updateDashboard() {
            $.ajax({
                url: var_ajax.ajax_url,
                type: 'POST',
                data: {
                    action: 'var_get_user_stats',
                    nonce: var_ajax.nonce
                },
                success: function(response) {
                    if (response.success && response.data) {
                        // به‌روزرسانی موجودی
                        $('.var-balance-amount-clean').text(response.data.balance.toLocaleString() + ' تومان');
                        
                        // به‌روزرسانی آمار امروز
                        $('.var-quick-stat-value-clean:first').text(response.data.today_videos.toLocaleString());
                        $('.var-quick-stat-value-clean:nth-child(2)').text(response.data.today_earnings.toLocaleString());
                        
                        // به‌روزرسانی آمار زیرمجموعه
                        if (response.data.referral_stats) {
                            $('.var-quick-stat-value-clean:nth-child(3)').text(response.data.referral_stats.total_referrals.toLocaleString());
                        }
                        
                        // به‌روزرسانی اطلاعات کیف پول در کارت
                        $('.var-wallet-stat-value-clean:first').text(response.data.total_earned.toLocaleString() + ' تومان');
                        if (response.data.referral_earnings !== undefined) {
                            $('.var-wallet-stat-value-clean:last').text(response.data.referral_earnings.toLocaleString() + ' تومان');
                        }
                    }
                }
            });
        }
        
        // به‌روزرسانی هر 60 ثانیه
        setInterval(updateDashboard, 60000);
    });
    </script>
    <?php
    return ob_get_clean();
}

/**
 * دریافت تعداد ویدیوهای تماشا شده توسط کاربر امروز
 */
private function get_today_videos_count($user_id) {
    global $wpdb;
    
    $today = date('Y-m-d');
    return $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}var_video_views 
        WHERE user_id = %d AND view_date = %s AND is_completed = 1",
        $user_id, $today
    )) ?: 0;
}
private function get_user_plan_simple($user_id) {
    global $wpdb;
    
    // ابتدا بررسی می‌کنیم آیا کاربر پلن فعال دارد
    $plan = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}var_user_plans 
        WHERE user_id = %d 
        AND status = 'active'
        AND expire_date > NOW()
        ORDER BY expire_date DESC 
        LIMIT 1",
        $user_id
    ));
    
    if ($plan) {
        // پلن‌های simple_plans
        $plans = array(
            'basic' => array(
                'name' => 'پلن پایه',
                'daily_video_limit' => 10,
                'video_reward_multiplier' => 1.0,
                'referral_rate' => 10
            ),
            'pro' => array(
                'name' => 'پلن حرفه‌ای',
                'daily_video_limit' => 50,
                'video_reward_multiplier' => 2.0,
                'referral_rate' => 15
            ),
            'vip' => array(
                'name' => 'پلن VIP',
                'daily_video_limit' => 999,
                'video_reward_multiplier' => 3.0,
                'referral_rate' => 20
            )
        );
        
        $plan_id = $plan->plan_id;
        
        return array(
            'plan_id' => $plan_id,
            'plan_name' => $plans[$plan_id]['name'] ?? 'ناشناخته',
            'expire_date' => $plan->expire_date,
            'daily_video_limit' => $plans[$plan_id]['daily_video_limit'] ?? 10,
            'video_reward_multiplier' => $plans[$plan_id]['video_reward_multiplier'] ?? 1.0,
            'referral_rate' => $plans[$plan_id]['referral_rate'] ?? VAR_REFERRAL_RATE
        );
    }
    
    // اگر کاربر پلن فعال ندارد، پلن رایگان برگردان
    return array(
        'plan_id' => 'free',
        'plan_name' => 'رایگان',
        'expire_date' => null,
        'daily_video_limit' => 3,
        'video_reward_multiplier' => 1.0,
        'referral_rate' => VAR_REFERRAL_RATE
    );
}
private function get_user_extra_info($user_id) {
    $meta_keys = [
        'full_name',
        'phone_number', 
        'national_code',
        'birth_date',
        'address',
        'bank_name',
        'card_number',
        'shaba_number'
    ];
    
    $info = [];
    foreach ($meta_keys as $key) {
        $meta_value = get_user_meta($user_id, 'var_' . $key, true);
        if ($meta_value) {
            $info[$key] = $meta_value;
        }
    }
    
    return $info;
}

/**
 * بررسی وضعیت تکمیل پروفایل کاربر
 */
private function check_profile_completion($user_info) {
    $required_fields = ['full_name', 'phone_number'];
    $optional_fields = ['national_code', 'birth_date', 'address', 'bank_name', 'card_number', 'shaba_number'];
    
    $total_fields = count($required_fields) + count($optional_fields);
    $completed_fields = 0;
    
    // بررسی فیلدهای اجباری
    $all_required_complete = true;
    foreach ($required_fields as $field) {
        if (!empty($user_info[$field])) {
            $completed_fields++;
        } else {
            $all_required_complete = false;
        }
    }
    
    // بررسی فیلدهای اختیاری
    foreach ($optional_fields as $field) {
        if (!empty($user_info[$field])) {
            $completed_fields++;
        }
    }
    
    $percentage = round(($completed_fields / $total_fields) * 100);
    
    return [
        'complete' => $all_required_complete,
        'percentage' => $percentage,
        'completed_fields' => $completed_fields,
        'total_fields' => $total_fields
    ];
}

/**
 * ماسک کردن شماره کارت برای نمایش امن
 */
private function mask_card_number($card_number) {
    if (strlen($card_number) !== 16) {
        return $card_number;
    }
    
    return substr($card_number, 0, 4) . ' **** **** ' . substr($card_number, -4);
}

/**
 * ماسک کردن شماره شبا برای نمایش امن
 */
private function mask_shaba_number($shaba_number) {
    if (strlen($shaba_number) !== 26) {
        return $shaba_number;
    }
    
    return substr($shaba_number, 0, 6) . ' **** **** **** **** ' . substr($shaba_number, -4);
}

/**
 * Ajax action برای به‌روزرسانی اطلاعات پروفایل
 */
public function ajax_update_profile() {
    if (!is_user_logged_in()) {
        wp_send_json_error(array('message' => 'لطفاً ابتدا وارد شوید.'));
    }
    
    if (!wp_verify_nonce($_POST['nonce'], 'var_frontend_nonce')) {
        wp_send_json_error(array('message' => 'خطای امنیتی.'));
    }
    
    $user_id = get_current_user_id();
    $fields = [
        'full_name' => sanitize_text_field($_POST['full_name'] ?? ''),
        'phone_number' => sanitize_text_field($_POST['phone_number'] ?? ''),
        'national_code' => sanitize_text_field($_POST['national_code'] ?? ''),
        'birth_date' => sanitize_text_field($_POST['birth_date'] ?? ''),
        'address' => sanitize_textarea_field($_POST['address'] ?? ''),
        'bank_name' => sanitize_text_field($_POST['bank_name'] ?? ''),
        'card_number' => sanitize_text_field($_POST['card_number'] ?? ''),
        'shaba_number' => sanitize_text_field($_POST['shaba_number'] ?? '')
    ];
    
    // اعتبارسنجی فیلدهای اجباری
    if (empty($fields['full_name'])) {
        wp_send_json_error(array('message' => 'نام و نام خانوادگی الزامی است.'));
    }
    
    if (empty($fields['phone_number']) || !preg_match('/^09[0-9]{9}$/', $fields['phone_number'])) {
        wp_send_json_error(array('message' => 'شماره تلفن معتبر وارد کنید (مثال: 09123456789).'));
    }
    
    // اعتبارسنجی کد ملی
    if (!empty($fields['national_code']) && !preg_match('/^[0-9]{10}$/', $fields['national_code'])) {
        wp_send_json_error(array('message' => 'کد ملی باید ۱۰ رقم باشد.'));
    }
    
    // اعتبارسنجی شماره کارت
    if (!empty($fields['card_number']) && !preg_match('/^[0-9]{16}$/', $fields['card_number'])) {
        wp_send_json_error(array('message' => 'شماره کارت باید ۱۶ رقم باشد.'));
    }
    
    // اعتبارسنجی شماره شبا
    if (!empty($fields['shaba_number']) && !preg_match('/^IR[0-9]{24}$/i', $fields['shaba_number'])) {
        wp_send_json_error(array('message' => 'شماره شبا باید با IR شروع شود و ۲۴ رقم داشته باشد.'));
    }
    
    // ذخیره اطلاعات در متا کاربر
    foreach ($fields as $key => $value) {
        if (!empty($value)) {
            update_user_meta($user_id, 'var_' . $key, $value);
        } else {
            delete_user_meta($user_id, 'var_' . $key);
        }
    }
    
    wp_send_json_success(array(
        'message' => 'اطلاعات پروفایل با موفقیت بروزرسانی شد.'
    ));
}

		
    // ==================== بقیه توابع بدون تغییر باقی می‌مانند ====================
    
    // تمامی توابع دیگر (start_session, load_textdomain, enqueue_admin_scripts, create_directories,
    // admin_dashboard, admin_videos, admin_wallets, admin_transactions, admin_stats, admin_settings,
    // handle_video_upload, handle_thumbnail_upload, add_videojs_footer, shortcode_video_ad,
    // shortcode_video_list, render_login_message, shortcode_stats, ajax_track_video,
    // ajax_nopriv_track_video, ajax_nopriv_complete_video, ajax_withdraw_request,
    // ajax_nopriv_withdraw_request, ajax_nopriv_deposit_request, ajax_check_daily_limit,
    // ajax_get_user_stats, ajax_load_more_transactions, ajax_nopriv_load_more_transactions,
    // ajax_get_video_data, ajax_nopriv_get_video_data, ajax_reset_video_session,
    // ajax_get_next_video, ajax_check_video_availability, ajax_handle_video_upload,
    // ajax_toggle_video, ajax_delete_video, ajax_update_balance, ajax_get_video_stats,
    // ajax_deposit_funds, ajax_approve_withdrawal, ajax_reject_deposit)
    // همگی بدون تغییر باقی می‌مانند و در کد اصلی موجود هستند.
    
    // فقط تابع ajax_deposit_request و ajax_approve_deposit که در بالا اصلاح شدند.
    
}

// راه‌اندازی پلاگین
Video_Ads_Rewards_System_Fixed::get_instance();

// ==================== توابع کمکی ====================

/**
 * تابع کمکی برای دریافت لینک referral در هر جای تمپلیت
 */
function var_get_referral_link($user_id = null) {
    if (!$user_id) {
        $user_id = get_current_user_id();
    }
    
    $plugin = Video_Ads_Rewards_System_Fixed::get_instance();
    return $plugin->generate_referral_link($user_id);
}

/**
 * تابع کمکی برای نمایش لینک referral
 */
function var_display_referral_link($user_id = null, $button_text = 'لینک معرفی من') {
    if (!is_user_logged_in() && !$user_id) {
        return '';
    }
    
    $link = var_get_referral_link($user_id);
    
    return sprintf(
        '<div class="var-referral-link-widget">
            <input type="text" value="%s" readonly class="var-referral-link-input">
            <button class="var-copy-link-btn" data-clipboard-text="%s">%s</button>
        </div>',
        esc_url($link),
        esc_url($link),
        esc_html($button_text)
    );
}

/**
 * تابع کمکی برای نمایش آمار referral
 */
function var_display_referral_stats($user_id = null) {
    if (!$user_id) {
        $user_id = get_current_user_id();
    }
    
    if (!$user_id) {
        return '';
    }
    
    $plugin = Video_Ads_Rewards_System_Fixed::get_instance();
    $stats = $plugin->get_user_referral_stats($user_id);
    
    ob_start();
    ?>
    <div class="var-referral-stats-widget">
        <div class="var-stat-item">
            <span class="var-stat-label">تعداد زیرمجموعه:</span>
            <span class="var-stat-value"><?php echo number_format($stats['total_referrals']); ?></span>
        </div>
        <div class="var-stat-item">
            <span class="var-stat-label">درآمد کل:</span>
            <span class="var-stat-value"><?php echo number_format($stats['total_earnings']); ?> تومان</span>
        </div>
        <div class="var-stat-item">
            <span class="var-stat-label">امروز:</span>
            <span class="var-stat-value"><?php echo number_format($stats['today_earnings']); ?> تومان</span>
        </div>
    </div>
    <?php
    return ob_get_clean();
	
}