<?php
/**
 * Plugin Name: OAK-Roles
 * Description: 允许用户拥有多个角色
 * Version: 1.0
 * Plugin URI: https://www.lilianhua.com/
 * Description: 本地头像设置,使用CDN加速头像
 * Author: OAK
 * Author URI: https://www.lilianhua.com/
 * Text Domain: multiple-roles-single
 */

if (!defined('ABSPATH')) {
    exit;
}

// 模型类 - 处理角色数据核心逻辑
class MRC_Model {
    /**
     * 获取所有可用角色
     */
    public function get_roles() {
        global $wp_roles;
        if (!isset($wp_roles)) {
            $wp_roles = new WP_Roles();
        }
        return apply_filters('mrc_get_roles', $wp_roles->role_names);
    }

    /**
     * 获取当前用户可编辑的角色
     */
    public function get_editable_roles() {
        $editable_roles = get_editable_roles();
        $final_roles = [];
        foreach ($editable_roles as $key => $role) {
            $final_roles[$key] = $role['name'];
        }
        return apply_filters('mrc_get_editable_roles', $final_roles);
    }

    /**
     * 获取指定用户的角色
     */
    public function get_user_roles($user_id = 0) {
        if (empty($user_id)) {
            return [];
        }

        $user = get_user_by('id', (int)$user_id);
        if (empty($user->roles)) {
            return [];
        }

        $all_roles = $this->get_roles();
        $roles = [];
        foreach ($user->roles as $role) {
            if (isset($all_roles[$role])) {
                $roles[$role] = $all_roles[$role];
            }
        }

        return apply_filters('mrc_get_user_roles', $roles);
    }

    /**
     * 更新用户角色
     */
    public function update_roles($user_id = 0, $roles = []) {
        do_action('mrc_before_update_roles', $user_id, $roles);

        // 验证角色数据
        $roles = array_map('sanitize_key', (array)$roles);
        $roles = array_filter($roles, 'get_role'); // 仅保留有效角色

        $user = get_user_by('id', (int)$user_id);
        if (!$user) {
            return false;
        }

        // 先移除所有可编辑角色
        $editable_roles = array_keys(get_editable_roles());
        foreach ($editable_roles as $role) {
            $user->remove_role($role);
        }

        // 添加新角色
        foreach ($roles as $role) {
            $user->add_role($role);
        }

        do_action('mrc_after_update_roles', $user_id, $roles, $user->roles);
        return true;
    }

    /**
     * 检查是否有权限更新角色
     */
    public function can_update_roles() {
        if (is_network_admin() || !current_user_can('promote_users')) {
            return false;
        }

        // 个人资料页限制（仅管理员可修改自己角色）
        if (defined('IS_PROFILE_PAGE') && IS_PROFILE_PAGE && !current_user_can('manage_options')) {
            return false;
        }

        return apply_filters('mrc_can_update_roles', true);
    }
}

// 复选框控制器 - 处理角色选择界面
class MRC_Checklist_Controller {
    private $model;

    public function __construct($model) {
        $this->model = $model;
        $this->register_hooks();
    }

    private function register_hooks() {
        // 移除默认角色下拉框
        add_action('admin_enqueue_scripts', [$this, 'enqueue_scripts']);
        
        // 显示复选框
        add_action('show_user_profile', [$this, 'output_checklist']);
        add_action('edit_user_profile', [$this, 'output_checklist']);
        add_action('user_new_form', [$this, 'output_checklist']);
        
        // 处理提交
        add_action('profile_update', [$this, 'process_submission']);
        add_action('user_register', [$this, 'process_submission']);

        // 多站点支持
        if (is_multisite()) {
            add_filter('signup_site_meta', [$this, 'mu_save_roles'], 10, 7);
            add_action('wpmu_activate_user', [$this, 'mu_apply_roles'], 10, 3);
        }
    }

    /**
     * 加载JS隐藏默认角色选择框
     */
    public function enqueue_scripts($hook) {
        if (!in_array($hook, ['user-edit.php', 'user-new.php'])) {
            return;
        }

        // 内联JS替代外部文件
        wp_add_inline_script('jquery', "
            jQuery(document).ready(function($){
                $('select[name=\"role\"]').closest('tr').remove();
            });
        ");
    }

    /**
     * 输出角色复选框
     */
    public function output_checklist($user) {
        if (!$this->model->can_update_roles()) {
            return;
        }

        // 输出验证nonce
        wp_nonce_field('mrc_update_roles', 'mrc_roles_nonce');

        // 准备数据
        $roles = $this->model->get_editable_roles();
        $user_roles = isset($user->roles) ? $user->roles : [];
        $is_new_user = isset($_POST['createuser']);
        $selected_roles = $is_new_user ? $this->validate_roles($_POST['mrc_roles'] ?? []) : [];

        // 输出复选框HTML（整合模板内容）
        echo '<h3>' . esc_html__('用户角色', 'multiple-roles-single') . '</h3>';
        echo '<table class="form-table"><tr><th><label>' . esc_html__('选择角色（可多选）', 'multiple-roles-single') . '</label></th><td>';
        
        foreach ($roles as $role_slug => $role_name) {
            $checked = false;
            if (!$is_new_user && in_array($role_slug, $user_roles)) {
                $checked = true;
            } elseif ($is_new_user && in_array($role_slug, $selected_roles)) {
                $checked = true;
            }

            echo '<label style="display:inline-block; margin-right:15px; margin-bottom:8px;">';
            echo '<input type="checkbox" name="mrc_roles[]" value="' . esc_attr($role_slug) . '" ' . checked($checked, true, false) . '> ';
            echo esc_html(translate_user_role($role_name)) . '</label>';
        }
        
        echo '<p class="description">' . esc_html__('用户将拥有所有选中角色的权限', 'multiple-roles-single') . '</p>';
        echo '</td></tr></table>';
    }

    /**
     * 验证提交的角色
     */
    private function validate_roles($submitted_roles) {
        $editable_roles = array_keys($this->model->get_editable_roles());
        return array_intersect((array)$submitted_roles, $editable_roles);
    }

    /**
     * 处理角色更新提交
     */
    public function process_submission($user_id) {
        // 验证权限和nonce
        if (!isset($_POST['mrc_roles_nonce']) || !wp_verify_nonce($_POST['mrc_roles_nonce'], 'mrc_update_roles')) {
            return;
        }

        if (!$this->model->can_update_roles()) {
            return;
        }

        $new_roles = $this->validate_roles($_POST['mrc_roles'] ?? []);
        $this->model->update_roles($user_id, $new_roles);
    }

    /**
     * 多站点：注册时保存角色
     */
    public function mu_save_roles($meta, $domain, $path, $title, $user, $user_email, $key) {
        if (!$this->model->can_update_roles() || !$this->verify_nonce()) {
            return $meta;
        }

        $roles = $this->validate_roles($_POST['mrc_roles'] ?? []);
        if (!empty($roles)) {
            $meta['mrc_roles'] = $roles;
        }
        return $meta;
    }

    /**
     * 多站点：激活后应用角色
     */
    public function mu_apply_roles($user_id, $password, $meta) {
        if (!empty($meta['mrc_roles'])) {
            $this->model->update_roles($user_id, $meta['mrc_roles']);
        }
    }

    /**
     * 验证nonce
     */
    private function verify_nonce() {
        return isset($_POST['mrc_roles_nonce']) && wp_verify_nonce($_POST['mrc_roles_nonce'], 'mrc_update_roles');
    }
}

// 角色列控制器 - 处理用户列表显示
class MRC_Column_Controller {
    private $model;

    public function __construct($model) {
        $this->model = $model;
        $this->register_hooks();
    }

    private function register_hooks() {
        add_filter('manage_users_columns', [$this, 'modify_role_column'], 11);
        add_filter('manage_users_custom_column', [$this, 'render_column_content'], 10, 3);
    }

    /**
     * 替换默认角色列
     */
    public function modify_role_column($columns) {
        if (isset($columns['role'])) {
            unset($columns['role']);
        }
        $columns['mrc_roles'] = esc_html__('角色', 'multiple-roles-single');
        return $columns;
    }

    /**
     * 渲染角色列内容
     */
    public function render_column_content($output, $column, $user_id) {
        if ($column !== 'mrc_roles') {
            return $output;
        }

        $roles = $this->model->get_user_roles($user_id);
        if (empty($roles)) {
            return esc_html__('无', 'multiple-roles-single');
        }

        $role_links = [];
        foreach ($roles as $slug => $name) {
            $role_links[] = '<a href="users.php?role=' . esc_attr($slug) . '">' . esc_html(translate_user_role($name)) . '</a>';
        }

        return implode(', ', $role_links);
    }
}

// 初始化插件
function mrc_init() {
    $model = new MRC_Model();
    new MRC_Checklist_Controller($model);
    new MRC_Column_Controller($model);
}
add_action('plugins_loaded', 'mrc_init');

// 加载翻译
add_action('init', 'mrc_load_textdomain');
function mrc_load_textdomain() {
    load_plugin_textdomain(
        'multiple-roles-single',
        false,
        dirname(plugin_basename(__FILE__)) . '/languages'
    );
}