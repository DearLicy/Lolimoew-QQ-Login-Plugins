<?php
/**
 * Plugin Name: Lolimoew主题QQ扫码登录插件
 * Description: 让用户使用QQ扫码登录WordPress
 * Version: 1.0
 * Author: 李初一
 * Author URI: https://github.com/DearLicy
 */

if (!defined('ABSPATH')) {
    exit;
}

// 定义插件常量
define('QQSKEY_LOGIN_VERSION', '1.0');
define('QQSKEY_LOGIN_PATH', plugin_dir_path(__FILE__));
define('QQSKEY_LOGIN_URL', plugin_dir_url(__FILE__));

// 插件激活时执行
register_activation_hook(__FILE__, function() {
    add_rewrite_rule('^oauth/qqskey/?$', 'index.php?oauth=qqskey', 'top');
    flush_rewrite_rules();
});

// 检查并定义wp_unique_username函数（如果不存在）
if (!function_exists('wp_unique_username')) {
    function wp_unique_username($username, $user_id = 0) {
        global $wpdb;
        
        $raw_username = $username;
        $suffix = 1;
        
        // 确保用户名唯一
        while (username_exists($username) && (!intval($user_id) || (intval($user_id) && get_user_by('login', $username)->ID != intval($user_id)))) {
            $username = $raw_username . $suffix;
            $suffix++;
        }
        
        return $username;
    }
}

function qqskey_ajax_save_login_info() {
    if (!isset($_POST['qqskey_login_info'])) {
        wp_send_json_error(array('msg' => '登录信息为空'));
    }

    // 验证和清理登录信息
    $login_info = json_decode(wp_unslash($_POST['qqskey_login_info']), true);
    
    if (!is_array($login_info)) {
        wp_send_json_error(array('msg' => '登录信息格式错误'));
    }

    // 保存登录信息到会话
    session_start();
    $_SESSION['qqskey_login_info'] = $login_info;
    
    wp_send_json_success(array('msg' => '登录信息已保存'));
}

// 为登录用户添加AJAX钩子
add_action('wp_ajax_qqskey_save_login_info', 'qqskey_ajax_save_login_info');
// 为未登录用户添加AJAX钩子
add_action('wp_ajax_nopriv_qqskey_save_login_info', 'qqskey_ajax_save_login_info');

// 处理QQ登录回调的AJAX函数 - 通过WordPress AJAX机制处理
function qqskey_ajax_login_callback() {
    // 检查会话中的登录信息
    session_start();
    if (!isset($_SESSION['qqskey_login_info'])) {
        wp_send_json_error(array('msg' => '未找到登录信息，请重新扫码登录'));
    }

    $login_info = $_SESSION['qqskey_login_info'];
    
    // 清除会话信息
    unset($_SESSION['qqskey_login_info']);

    // 检查登录是否成功
    if ($login_info['saveOK'] != 0) {
        wp_send_json_error(array('msg' => isset($login_info['msg']) ? $login_info['msg'] : '未知错误'));
    }

    $user_id = $login_info['uin'];
    $nickname = $login_info['nick'];
    $skey = $login_info['skey'];
    $pskey = $login_info['pskey'];
    $superkey = $login_info['superkey'];

    // 获取会话中的绑定模式和重定向URL
    $bind_mode = isset($_SESSION['qqskey_bind_mode']) ? $_SESSION['qqskey_bind_mode'] : false;
    $redirect_url = isset($_SESSION['qqskey_redirect_url']) ? $_SESSION['qqskey_redirect_url'] : false;
    
    // 清除会话中的绑定相关参数
    unset($_SESSION['qqskey_bind_mode'], $_SESSION['qqskey_redirect_url']);

    // 检查该用户是否已经绑定其他账号
    $args = array(
        'meta_key' => 'oauth_qqskey_openid',
        'meta_value' => $user_id,
        'number' => 1,
        'count_total' => false
    );
    $existing_users = get_users($args);
    $existing_user_id = !empty($existing_users) ? $existing_users[0]->ID : null;

    // 如果是绑定模式且已存在该QQ账号绑定的用户，提示错误
    if ($bind_mode && $existing_user_id) {
        error_log('QQSKEY Login Error - User ID already bound to another account');
        wp_send_json_error(array('msg' => '该QQ账号已被其他用户绑定'));
    }

    // 如果用户已经登录（绑定模式）
    $current_user_id = get_current_user_id();
    if ($bind_mode && $current_user_id) {
        // 绑定QQ账号到当前登录用户
        update_user_meta($current_user_id, 'oauth_qqskey_openid', $user_id);
        update_user_meta($current_user_id, 'oauth_qqskey_getUserInfo', array(
            'uin' => $user_id,
            'nick' => $nickname,
            'skey' => $skey,
            'pskey' => $pskey,
            'superkey' => $superkey
        ));
        
        // 返回成功信息和重定向URL
        wp_send_json_success(array(
            'msg' => 'QQ账号绑定成功',
            'redirect_url' => $redirect_url && filter_var($redirect_url, FILTER_VALIDATE_URL) ? $redirect_url : home_url()
        ));
    }

    // 如果已经存在该QQ账号绑定的用户，直接登录
    if ($existing_user_id) {
        // 更新用户信息
        update_user_meta($existing_user_id, 'oauth_qqskey_getUserInfo', array(
            'uin' => $user_id,
            'nick' => $nickname,
            'skey' => $skey,
            'pskey' => $pskey,
            'superkey' => $superkey
        ));
        
        // 登录该用户
        wp_set_auth_cookie($existing_user_id, true);
        
        // 返回成功信息和重定向URL
        wp_send_json_success(array(
            'msg' => '登录成功',
            'redirect_url' => $redirect_url && filter_var($redirect_url, FILTER_VALIDATE_URL) ? $redirect_url : home_url()
        ));
    }

    // 创建新用户
    $username = wp_unique_username('qq_' . $user_id);
    $email = $user_id . '@qq.com';
    $password = wp_generate_password(12, true);
    
    // 创建用户
    $new_user_id = wp_create_user($username, $password, $email);
    
    if (is_wp_error($new_user_id)) {
        error_log('QQSKEY Login Error - User Creation Failed: ' . $new_user_id->get_error_message());
        wp_send_json_error(array('msg' => '创建用户失败: ' . $new_user_id->get_error_message()));
    }
    
    // 更新用户信息
    wp_update_user(array(
        'ID' => $new_user_id,
        'display_name' => $nickname,
        'nickname' => $nickname
    ));
    
    // 存储QQ相关信息
    update_user_meta($new_user_id, 'oauth_qqskey_openid', $user_id);
    update_user_meta($new_user_id, 'oauth_qqskey_getUserInfo', array(
        'uin' => $user_id,
        'nick' => $nickname,
        'skey' => $skey,
        'pskey' => $pskey,
        'superkey' => $superkey
    ));
    
    // 登录新用户
    wp_set_auth_cookie($new_user_id, true);
    
    // 返回成功信息和重定向URL
    wp_send_json_success(array(
        'msg' => '登录成功',
        'redirect_url' => $redirect_url && filter_var($redirect_url, FILTER_VALIDATE_URL) ? $redirect_url : home_url()
    ));
}

// 通用JSON响应函数
function wp_send_json($data) {
    wp_send_json($data);
}

// AJAX处理函数 - 获取QQ登录二维码
function qqskey_get_qrpic() {
    // 包含必要的登录类文件
    include_once QQSKEY_LOGIN_PATH . 'class/login.php';
    
    try {
        // 调用原始的获取二维码函数
        $login = new qq_login();
        $result = $login->getqrpic();
        
        // 返回JSON响应
        wp_send_json($result);
    } catch (Exception $e) {
        wp_send_json_error(array('msg' => '获取二维码失败: ' . $e->getMessage()));
    }
}

// AJAX处理函数 - 检查二维码扫码状态
function qqskey_qrlogin() {
    // 获取qrsig参数
    $qrsig = isset($_POST['qrsig']) ? sanitize_text_field($_POST['qrsig']) : '';
    
    if (empty($qrsig)) {
        wp_send_json_error(array('msg' => '缺少必要参数'));
    }
    
    // 包含必要的登录类文件
    include_once QQSKEY_LOGIN_PATH . 'class/login.php';
    
    try {
        // 调用原始的扫码登录验证函数
        $login = new qq_login();
        $result = $login->qrlogin($qrsig);
        
        // 返回JSON响应
        wp_send_json($result);
    } catch (Exception $e) {
        wp_send_json_error(array('msg' => '验证失败: ' . $e->getMessage()));
    }
}

// 添加AJAX钩子
add_action('wp_ajax_qqskey_get_qrpic', 'qqskey_get_qrpic');
add_action('wp_ajax_nopriv_qqskey_get_qrpic', 'qqskey_get_qrpic');
add_action('wp_ajax_qqskey_qrlogin', 'qqskey_qrlogin');
add_action('wp_ajax_nopriv_qqskey_qrlogin', 'qqskey_qrlogin');
add_action('wp_ajax_qqskey_login_callback', 'qqskey_ajax_login_callback');
add_action('wp_ajax_nopriv_qqskey_login_callback', 'qqskey_ajax_login_callback');

// 添加QQSKEY登录URL
function add_qqskey_oauth_login_url($type, $rurl = '') {
    // 构建基础URL
    $base_url = home_url('/oauth/qqskey/');
    
    // 准备查询参数数组
    $query_args = array(
        'login' => 'true'
    );
    
    // 如果提供了重定向URL，添加到查询参数中
    if (!empty($rurl)) {
        // 注意：不要在这里对rurl进行额外编码，http_build_query会处理编码
        $query_args['rurl'] = $rurl;
        $query_args['bind'] = 'qqskey';
    }
    
    // 使用http_build_query构建查询字符串，确保正确编码
    $query_string = http_build_query($query_args);
    
    // 使用esc_url_raw函数确保整个URL正确编码且安全
    $login_url = esc_url_raw($base_url . '?' . $query_string);
    
    return $login_url;
}


// 添加QQ扫码登录按钮样式和JavaScript
function qqskey_login_assets() {
    $login_page_url = add_qqskey_oauth_login_url('qqskey');
    ?>
    <style>
        /* QQ登录按钮样式 - 匹配p-signin.php页面的样式 */
        .social-login-item.qq {
            background: #12B7F5 !important;
            color: #fff !important;
            padding: 8px 16px;
            text-align: center;
            border-radius: 0.5rem;
            display: inline-block;
            align-items: center;
            justify-content: center;
            text-decoration: none;
            margin: 15px 0 0 0;
            width: 100%;
            transition: all 0.3s;
            border: none;
        }
        
        .social-login-item.qq:hover {
            background: #0da3e2 !important;
            color: #fff !important;
            text-decoration: none;
        }

        .social-login-item.qq i {
            margin-right: 8px;
        }

        /* 分割线样式 */
        .login-divider {
            text-align: center;
            margin: 20px 0 10px 0;
            position: relative;
        }

        .login-divider::before {
            content: '';
            position: absolute;
            top: 50%;
            left: 0;
            right: 0;
            height: 1px;
            background-color: #e0e0e0;
        }

        .login-divider::after {
            content: '其他登录方式';
            position: relative;
            background-color: #fff;
            padding: 0 15px;
            color: #999;
            font-size: 12px;
        }

        /* 深色模式适配 */
        [data-bs-theme="dark"] .login-divider::before {
            background-color: #333;
        }

        [data-bs-theme="dark"] .login-divider::after {
            background-color: #1e1e1e;
            color: #666;
        }
        </style>
    <script>
        // 使用原生JS插入登录按钮
        document.addEventListener('DOMContentLoaded', function() {
            // QQ扫码登录按钮HTML
            var loginPageUrl = '<?php echo esc_url($login_page_url); ?>';
            var qqskeyButton = '<div class="login-divider"></div><a rel="nofollow" title="QQ扫码登录" href="' + loginPageUrl + '" class="social-login-item qq"><i class="fa fa-qq"></i>QQ扫码登录</a>';
            
            // 插入登录按钮到登录表单
            function insertLoginButton() {
                var loginForm = document.getElementById('loginform');
                if (loginForm && !loginForm.querySelector('.social-login-item.qq')) {
                    // 将按钮添加到登录按钮之后
                    var submitButton = loginForm.querySelector('button[type="submit"]');
                    if (submitButton) {
                        var container = document.createElement('div');
                        container.innerHTML = qqskeyButton;
                        // 一次性插入所有元素
                        submitButton.parentNode.insertAdjacentElement('afterend', container);
                    }
                }
            }

            // 初始插入
            insertLoginButton();

            // 简单的轮询检查，确保在动态生成的表单中也能添加按钮
            var checkInterval = setInterval(function() {
                insertLoginButton();
                // 5秒后停止检查
                setTimeout(function() {
                    clearInterval(checkInterval);
                }, 5000);
            }, 500);
        });
        </script>
    <?php
}

/**
 * 添加社交登录（QQ）功能到用户中心
 * 将绑定/解绑功能添加在更新头像下方
 */
function qqskey_add_social_login_to_user_center() {
    // 只在用户中心页面执行
    if (!is_page_template('user.php') && !strpos($_SERVER['REQUEST_URI'], 'user')) {
        return;
    }
    
    // 只对登录用户显示
    if (!is_user_logged_in()) {
        return;
    }
    
    $current_user = wp_get_current_user();
    // 使用与登录回调函数一致的meta key
    $qq_openid = get_user_meta($current_user->ID, 'oauth_qqskey_openid', true);
    
    // 生成绑定URL
    $bind_url = add_qqskey_oauth_login_url('qqskey', get_permalink());
    
    // 准备社交登录功能的HTML和JS
    ?>
    <!-- 保留原有的jQuery，确保功能正常 -->
    <script src="https://apps.bdimg.com/libs/jquery/2.1.4/jquery.min.js"></script>
    <script>
        // 等待DOM加载完成
        document.addEventListener("DOMContentLoaded", function() {
            // 查找头像元素，作为我们插入社交登录功能的参考点
            var avatarElement = document.getElementById("user-avatar");
            
            if (avatarElement) {
                // 查找头像元素的父容器
                var parentContainer = avatarElement.closest("table");
                
                if (parentContainer) {
                    // 创建社交登录功能的HTML结构
                    var socialLoginHTML = `
                        <div class="social-login-section" style="margin-top: 20px; padding: 15px; border: 1px solid #e9ecef; border-radius: 6px; background-color: #f8f9fa;">
                            <h4 style="margin-bottom: 15px; color: #495057;"><i class="fa fa-qq" style="color: #12B7F5; margin-right: 10px;"></i>社交登录</h4>
                            <div id="qq-social-login-status" style="margin-bottom: 15px;">
                                <?php if ($qq_openid) : ?>
                                    <p style="color: #28a745;"><i class="fa fa-check-circle"></i> 您已绑定QQ账号</p>
                                <?php else : ?>
                                    <p style="color: #6c757d;"><i class="fa fa-info-circle"></i> 您尚未绑定QQ账号</p>
                                <?php endif; ?>
                            </div>
                            <div id="qq-social-login-actions">
                                <?php if ($qq_openid) : ?>
                                    <button id="qq-unbind-btn" class="btn btn-danger btn-sm" style="margin-right: 10px;"><i class="fa fa-unlink"></i> 解除绑定</button>
                                <?php else : ?>
                                    <a href="<?php echo esc_url($bind_url); ?>" class="btn btn-primary btn-sm" title="绑定QQ账号"><i class="fa fa-link"></i> 绑定QQ账号</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    `;
                    
                    // 创建一个临时容器来解析HTML
                    var tempContainer = document.createElement('div');
                    tempContainer.innerHTML = socialLoginHTML;
                    
                    // 插入到参考元素之后
                    parentContainer.parentNode.insertBefore(tempContainer.firstElementChild, parentContainer.nextSibling);
                    
                    // 无需添加绑定按钮的点击事件，因为已经直接使用a标签
                    
                    // 添加解绑按钮的点击事件
                    var unbindBtn = document.getElementById('qq-unbind-btn');
                    if (unbindBtn) {
                        unbindBtn.addEventListener('click', function() {
                            if (confirm('确定要解除QQ账号绑定吗？解除后将无法使用QQ扫码登录。')) {
                                // 发送解绑请求
                                var xhr = new XMLHttpRequest();
                                xhr.open('POST', '<?php echo admin_url('admin-ajax.php'); ?>', true);
                                xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
                                xhr.onreadystatechange = function() {
                                    if (xhr.readyState === 4 && xhr.status === 200) {
                                        var response = JSON.parse(xhr.responseText);
                                        if (response.success) {
                                            alert('QQ账号解除绑定成功！');
                                            location.reload();
                                        } else {
                                            alert('解除绑定失败：' + (response.data ? response.data.message : '未知错误'));
                                        }
                                    }
                                };
                                xhr.send('action=qqskey_unbind_account');
                            }
                        });
                    }
                }
            }
        });
    </script>
    <?php
}

// 添加到wp_footer钩子，确保在页面底部加载
add_action('wp_footer', 'qqskey_add_social_login_to_user_center');

/**
 * 处理QQ账号解绑请求
 */
function qqskey_handle_unbind_account() {
    // 验证用户是否登录
    if (!is_user_logged_in()) {
        wp_send_json_error(array('message' => '请先登录'));
    }
    
    $current_user = wp_get_current_user();
    
    // 删除用户的QQ绑定信息，使用与登录回调函数一致的meta key
    delete_user_meta($current_user->ID, 'oauth_qqskey_openid');
    delete_user_meta($current_user->ID, 'oauth_qqskey_getUserInfo');
    
    // 记录日志（可选）
    error_log('用户 ' . $current_user->user_login . ' (ID: ' . $current_user->ID . ') 解除了QQ账号绑定。');
    
    wp_send_json_success(array('message' => 'QQ账号解除绑定成功！'));
}

// 注册AJAX动作
add_action('wp_ajax_qqskey_unbind_account', 'qqskey_handle_unbind_account');

/**
 * 处理绑定模式的登录
 */
function qqskey_handle_bind_mode() {
    if (isset($_GET['action']) && $_GET['action'] === 'bind') {
        // 设置绑定模式标志
        @session_start();
        $_SESSION['qqskey_bind_mode'] = true;
    }
}

// 添加到init钩子，处理绑定模式
add_action('init', 'qqskey_handle_bind_mode');
add_action('wp_footer', 'qqskey_login_assets');

// 注册query_var以便WordPress能够正确识别oauth参数
function qqskey_register_query_vars($vars) {
    $vars[] = 'oauth';
    return $vars;
}
add_filter('query_vars', 'qqskey_register_query_vars');

// 处理QQ扫码登录页面请求
function qqskey_handle_login_page() {
    // 同时检查query_var和$_GET参数，确保可靠性
    if (get_query_var('oauth') === 'qqskey' || (isset($_GET['oauth']) && sanitize_text_field($_GET['oauth']) === 'qqskey')) {
        // 保存绑定相关参数到会话
        session_start();
        if (isset($_GET['bind'])) {
            $_SESSION['qqskey_bind_mode'] = sanitize_text_field($_GET['bind']);
        }
        if (isset($_GET['rurl'])) {
            $_SESSION['qqskey_redirect_url'] = sanitize_text_field($_GET['rurl']);
        }
        
        // 显示扫码登录页面
        qqskey_login_page();
        exit;
    }
}
add_action('template_redirect', 'qqskey_handle_login_page');

// 扫码登录页面
function qqskey_login_page() {
    @session_start();
    $redirect_to = !empty($_GET['redirect_to']) ? $_GET['redirect_to'] : home_url();

    // 使用p-signin.php中的背景图片配置
    $background_url = get_boxmoe('boxmoe_user_login_bg') ? get_boxmoe('boxmoe_user_login_bg') : 'https://api.boxmoe.com/random.php';
    

    ?>

<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
   <meta charset="utf-8">
   <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
   <title>QQ扫码登陆</title>
   <link rel="icon" href="<?php echo boxmoe_favicon(); ?>" type="image/x-icon">
    <?php boxmoe_keywords(); ?>
    <?php boxmoe_description(); ?>
    <?php ob_start();wp_head();$wp_head_output = ob_get_clean();echo preg_replace('/\n/', "\n    ", trim($wp_head_output))."\n    ";?>
    
    <style>
        /* 继承p-signin.php的样式 */
        body {
            margin: 0;
            padding: 0;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
        }
        
        /* 二维码样式 */
        #qrimg {
            margin: 0 auto;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 180px;
        }
        
        #qrcodeimg {
            width: 180px;
            height: 180px;
            margin: 0 auto;
            padding: 8px;
            background: white;
            border: 1px solid #dee2e6;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.05);
            border-radius: 6px;
            cursor: pointer;
            transition: transform 0.2s;
        }
        
        #qrcodeimg:hover {
            transform: scale(1.02);
        }
        
        /* 状态信息样式 */
        .status-info {
            margin-top: 20px;
            font-size: 14px;
            color: #6c757d;
            font-weight: 500;
            text-align: center;
        }
        
        /* 加载动画 */
        .loading-dots {
            color: #12B7F5;
            font-weight: bold;
            animation: blink 1.4s infinite both;
        }
        
        @keyframes blink {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.3; }
        }
        
        .loading-dots span:nth-child(2) { animation-delay: 0.2s; }
        .loading-dots span:nth-child(3) { animation-delay: 0.4s; }
        
        /* 倒计时信息 */
        .timer-info {
            margin-top: 15px;
            padding-top: 15px;
            border-top: 1px dashed #e9ecef;
            text-align: center;
            font-size: 13px;
            color: #6c757d;
        }
        
        .countdown {
            color: #12B7F5;
            font-weight: 600;
            margin: 0 4px;
        }
        
        .refresh-btn {
            color: #12B7F5;
            cursor: pointer;
            font-weight: 500;
            margin-left: 8px;
            transition: color 0.2s;
            text-decoration: none;
        }
        
        .refresh-btn:hover {
            color: #0da3e2;
        }
        
        /* 返回登录按钮 - 使用p-signin.php的按钮样式 */
        .back-to-login {
            margin-top: 20px;
        }
        
        .back-to-login a {
            display: inline-block;
            padding: 8px 16px;
            background: #f8f9fa;
            color: #6c757d;
            border: 1px solid #dee2e6;
            border-radius: var(--bs-btn-border-radius);
            text-decoration: none;
            transition: all 0.3s;
            width: 100%;
            max-width: 300px;
        }
        
        .back-to-login a:hover {
            background: #e9ecef;
            color: #495057;
        }
        
        /* 深色模式适配 */
        [data-bs-theme="dark"] #qrcodeimg {
            background: #2c2c2c;
            border-color: #444;
        }
        
        [data-bs-theme="dark"] .status-info {
            color: #ccc;
        }
        
        [data-bs-theme="dark"] .timer-info {
            color: #aaa;
            border-top-color: #444;
        }
        
        [data-bs-theme="dark"] .back-to-login a {
            background: #333;
            color: #ccc;
            border-color: #555;
        }
        
        [data-bs-theme="dark"] .back-to-login a:hover {
            background: #444;
            color: #fff;
        }
        
        /* 响应式调整 */
        @media (max-width: 768px) {
            #qrcodeimg {
                width: 160px;
                height: 160px;
            }
        }
        
        @media (max-width: 480px) {
            #qrcodeimg {
                width: 140px;
                height: 140px;
            }
        }
    </style>
</head>

<body>
   <main>
      <div class="position-relative h-100 login_register_page">
         <div class="container d-flex flex-wrap justify-content-center vh-100 align-items-center w-lg-50 position-lg-absolute">
            <div class="row justify-content-center">
               <div class="w-100 align-self-end col-12">
                  <div class="text-center mb-3">
                     <a href="<?php echo get_option('home'); ?>"><?php boxmoe_logo(); ?></a>
                     <h2 class="mb-1">QQ扫码登录</h2>
                     <p class="mb-0">
                        如果你还没有账号可以点击
                        <a href="<?php echo boxmoe_sign_up_link_page(); ?>" class="text-primary">注册</a>
                     </p>
                  </div>
                  
                  <!-- 二维码登录区域 -->
                  <div class="needs-validation mb-6 p-5 border rounded-lg bg-white shadow-sm">
                      <div id="qrimg"></div>
                      <div class="status-info">
                          <span id="loginmsg">使用QQ手机版扫描二维码</span>
                          <span id="loginload" class="loading-dots">
                              <span>.</span><span>.</span><span>.</span>
                          </span>
                      </div>

                      <div class="timer-info">
                          二维码有效期剩余 <span id="countdown" class="countdown">120</span> 秒
                          <span id="refresh-btn" class="refresh-btn"><i class="fa fa-refresh"></i> 刷新</span>
                      </div>
                  </div>
                  
                  <!-- 登录消息区域，与p-signin.php保持一致 -->
                  <div id="login-message"></div>
                  
                  <div class="back-to-login text-center">
                      <a href="<?php echo home_url(); ?>">返回首页</a>
                  </div>
                  
                  <div class="text-center mt-7">
                     <div class="small mb-3 mb-lg-0 text-body-tertiary">
                        Copyright © 2025 
                        <span class="text-primary"><a href="<?php echo get_option('home'); ?>"><?php echo get_bloginfo('name'); ?></a></span>
                        | Theme by
                        <span class="text-primary"><a href="https://www.boxmoe.com">Boxmoe</a></span> powered by WordPress
                     </div>
                  </div>
               </div>
            </div>
         </div>
         
         <!-- 背景图片区域，与p-signin.php保持一致 -->
         <div class="position-fixed top-0 end-0 w-50 h-100 d-none d-lg-block vh-100" style="background-image: url(<?php echo $background_url; ?>); background-position: center; background-repeat: no-repeat; background-size: cover;transform: skewX(-10deg);right:-8rem!important;">
         </div>
      </div>

      <!-- 主题切换按钮，与p-signin.php保持一致 -->
      <div class="position-absolute start-0 bottom-0 m-4">
         <div class="dropdown">
            <button
                    class="float-btn bd-theme btn btn-light btn-icon rounded-circle d-flex align-items-center"
                    type="button"
                    aria-expanded="false"
                    data-bs-toggle="dropdown"
                    aria-label="Toggle theme (auto)">
                    <i class="fa fa-adjust"></i>
                    <span class="visually-hidden bs-theme-text">主题颜色切换</span>
                </button>
                <ul class="bs-theme dropdown-menu dropdown-menu-end shadow" aria-labelledby="bs-theme-text">
                    <li>
                        <button type="button" class="dropdown-item d-flex align-items-center" data-bs-theme-value="light" aria-pressed="false">
                            <i class="fa fa-sun-o"></i>
                            <span class="ms-2">Light</span>
                        </button>
                    </li>
                    <li>
                        <button type="button" class="dropdown-item d-flex align-items-center" data-bs-theme-value="dark" aria-pressed="false">
                            <i class="fa fa-moon-o"></i>
                            <span class="ms-2">Dark</span>
                        </button>
                    </li>
                    <li>
                        <button type="button" class="dropdown-item d-flex align-items-center active" data-bs-theme-value="auto" aria-pressed="true">
                            <i class="fa fa-adjust"></i>
                            <span class="ms-2">Auto</span>
                        </button>
                    </li>
                </ul>
         </div>
      </div>
   </main>

    <script src="https://apps.bdimg.com/libs/jquery/2.1.4/jquery.min.js"></script>
    <script>
        // 通知函数，与p-signin.php中的样式保持一致
        function showNotification(message, type = 'danger') {
            // 清除之前的消息
            const messageElement = document.getElementById('login-message');
            messageElement.innerHTML = '';
            
            // 创建新的通知消息
            const alertClass = type === 'success' ? 'alert-success' : 'alert-danger';
            const notification = document.createElement('div');
            notification.className = `alert ${alertClass} mt-3`;
            notification.textContent = message;
            
            // 添加到消息区域
            messageElement.appendChild(notification);
            
            // 成功消息3秒后自动消失
            if (type === 'success') {
                setTimeout(() => {
                    notification.style.opacity = '0';
                    notification.style.transition = 'opacity 0.5s ease';
                    setTimeout(() => {
                        notification.remove();
                    }, 500);
                }, 3000);
            }
        }

        var interval1, interval2, countdown = 120;
        
        // 页面加载完成后获取二维码
        $(document).ready(function() {
            getqrpic();
            
            // 手动刷新按钮
            $('#refresh-btn').on('click', function() {
                getqrpic();
            });
        });

        // 获取二维码函数
        function getqrpic() {
            // 清除定时器
            cleartime();
            
            // 重置倒计时
            countdown = 120;
            $('#countdown').text(countdown);
            
            // 重置状态信息
            $('#loginmsg').text('使用QQ手机版扫描二维码');
            
            // 显示加载动画
            $('#qrimg').html('<div style="display: flex; justify-content: center; align-items: center; width: 180px; height: 180px; margin: 0 auto;">' +
                '<div style="width: 40px; height: 40px; border: 3px solid #f3f3f3; border-top: 3px solid #12B7F5; border-radius: 50%; animation: spin 1s linear infinite;"></div>' +
                '</div>');
            
            // 使用WordPress AJAX获取二维码
            $.ajax({
                url: '<?php echo admin_url('admin-ajax.php'); ?>',
                type: 'POST',
                data: {
                    action: 'qqskey_get_qrpic',
                },
                dataType: 'json',
                // 添加数据过滤器来处理可能的null前缀
                dataFilter: function(data) {
                    // 移除可能的null前缀
                    if (data.startsWith('null{')) {
                        data = data.substring(4);
                    }
                    return data;
                },
                success: function(d) {
                    if (d.saveOK == 0) {
                        $('#qrimg').attr('qrsig', d.qrsig);
                        $('#qrimg').attr('qrurl', d.qrcode);
                        $('#qrimg').html('<img id="qrcodeimg" onclick="getqrpic()" src="data:image/png;base64,' + d.data + '" title="点击刷新" style="max-width: 100%; border-radius: 4px;">');
                        
                        // 启动定时器
                        interval1 = setInterval(updateCountdown, 1000);
                        interval2 = setInterval(qrlogin, 3000);
                    } else {
                        showNotification(d.msg || '获取二维码失败');
                        $('#qrimg').html('<div style="color: #dc3545; padding: 20px;"><i class="fa fa-exclamation-circle" style="font-size: 40px;"></i><p>获取二维码失败</p></div>');
                    }
                },
                error: function() {
                    showNotification('获取二维码失败，请稍后重试');
                    $('#qrimg').html('<div style="color: #dc3545; padding: 20px;"><i class="fa fa-exclamation-circle" style="font-size: 40px;"></i><p>网络连接失败</p></div>');
                }
            });
        }

        // 更新倒计时
        function updateCountdown() {
            countdown--;
            $('#countdown').text(countdown);
            
            if (countdown <= 0) {
                // 二维码过期，重新获取
                getqrpic();
            }
        }

        // 登录检查函数
        function qrlogin() {
            var qrsig = $('#qrimg').attr('qrsig');
            if (!qrsig) return;
            
            // 使用WordPress AJAX检查登录状态
            $.ajax({
                url: '<?php echo admin_url('admin-ajax.php'); ?>',
                type: 'POST',
                data: {
                    action: 'qqskey_qrlogin',
                    qrsig: qrsig,
                },
                dataType: 'json',
                // 添加数据过滤器来处理可能的null前缀
                dataFilter: function(data) {
                    // 移除可能的null前缀
                    if (data.startsWith('null{')) {
                        data = data.substring(4);
                    }
                    return data;
                },
                success: function(d) {
                    if (d.saveOK == 0) {
                        // 登录成功，保存登录信息并调用回调函数
                            $.ajax({
                                url: '<?php echo admin_url('admin-ajax.php'); ?>',
                                type: 'POST',
                                data: {
                                    action: 'qqskey_save_login_info',
                                    qqskey_login_info: JSON.stringify(d),
                                },
                                dataType: 'json',
                                // 添加数据过滤器来处理可能的null前缀
                                dataFilter: function(data) {
                                    // 移除可能的null前缀
                                    if (data.startsWith('null{')) {
                                        data = data.substring(4);
                                    }
                                    return data;
                                },
                                success: function(response) {
                                if (response.success) {
                                    // 直接调用登录回调处理函数
                                        $.ajax({
                                            url: '<?php echo admin_url('admin-ajax.php'); ?>',
                                            type: 'POST',
                                            data: {
                                                action: 'qqskey_login_callback',
                                            },
                                            dataType: 'json',
                                            // 添加数据过滤器来处理可能的null前缀
                                            dataFilter: function(data) {
                                                // 移除可能的null前缀
                                                if (data.startsWith('null{')) {
                                                    data = data.substring(4);
                                                }
                                                return data;
                                            },
                                            success: function(result) {
                                            if (result.success) {
                                                // 显示成功信息并跳转到指定URL
                                                showNotification(result.data.msg);
                                                setTimeout(function() {
                                                    window.location.href = result.data.redirect_url;
                                                }, 1000);
                                            } else {
                                                showNotification(result.data.msg || '登录失败');
                                            }
                                        },
                                        error: function() {
                                            showNotification('处理登录信息失败，请重试');
                                        }
                                    });
                                } else {
                                    showNotification(response.data ? response.data.msg : '保存登录信息失败');
                                }
                            },
                            error: function() {
                                showNotification('保存登录信息失败，请重试');
                            }
                        });
                    } else if (d.saveOK == 1) {
                        // 二维码过期，重新获取
                        getqrpic();
                        $('#loginmsg').text('请重新扫描二维码');
                    } else if (d.saveOK == 2) {
                        // 等待扫码
                        $('#loginmsg').text('使用QQ手机版扫描二维码');
                    } else if (d.saveOK == 3) {
                        // 用户已扫码，等待确认
                        $('#loginmsg').text('扫描成功，请在手机上确认授权');
                    } else {
                        // 其他错误
                        cleartime();
                        $('#loginmsg').text(d.msg || '登录失败');
                        showNotification(d.msg || '登录失败');
                    }
                },
                error: function() {
                    cleartime();
                    $('#loginmsg').text('网络错误，请稍后重试');
                    showNotification('网络错误，请稍后重试');
                }
            });
        }

        // 清除定时器函数
        function cleartime() {
            if (interval1) clearInterval(interval1);
            if (interval2) clearInterval(interval2);
        }
    </script>
    
    <?php wp_footer(); ?>
</body>

</html>

    <?php
}