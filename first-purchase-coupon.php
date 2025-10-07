<?php
/**
 * Plugin Name: Cupón Primera Compra
 * Description: Aplica automáticamente un cupón solo en la primera compra del usuario, configurable desde el admin.
 * Version: 1.1.0
 * Author: Orlando Montesinos Quintana
 * Author URI: https://orlandomontesinos.com/
 * License: GPL v2 or later
 * Text Domain: first-purchase-coupon
 * Requires at least: 5.0
 * Requires PHP: 7.2
 * WC requires at least: 4.0
 * WC tested up to: 8.0
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

// Verificar que WooCommerce está activo
if (!class_exists('WooCommerce')) {
    return;
}

class First_Purchase_Coupon {

    private $option_name = 'first_purchase_coupon_options';
    private $defaults = [
        'coupon_code'      => 'PRIMERA_COMPRA',
        'discount_amount'  => 10,
        'discount_type'    => 'percent',
    ];

    public function __construct() {
        // Admin settings
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);

        // Crear o actualizar el cupón
        add_action('init', [$this, 'create_or_update_coupon']);

        // Aplicar cupón automáticamente
        add_action('woocommerce_before_cart', [$this, 'apply_first_purchase_coupon']);
        add_action('woocommerce_before_checkout_form', [$this, 'apply_first_purchase_coupon']);

        // Validar que sea la primera compra antes de procesar el pago
        add_action('woocommerce_checkout_process', [$this, 'validate_first_purchase']);

        // Marcar que el usuario ya realizó su primera compra
        add_action('woocommerce_order_status_completed', [$this, 'mark_first_purchase_used']);
        add_action('woocommerce_order_status_processing', [$this, 'mark_first_purchase_used']);

        // Mostrar mensaje en el carrito
        add_action('woocommerce_before_cart', [$this, 'show_first_purchase_message']);
    }

    /**
     * Obtener opciones actuales
     */
    private function get_option($key) {
        $options = get_option($this->option_name, $this->defaults);
        return isset($options[$key]) ? $options[$key] : $this->defaults[$key];
    }

    /**
     * Crear o actualizar el cupón automáticamente
     */
    public function create_or_update_coupon() {
        $coupon_code = $this->get_option('coupon_code');
        $discount_amount = $this->get_option('discount_amount');
        $discount_type = $this->get_option('discount_type');

        $coupon_id = wc_get_coupon_id_by_code($coupon_code);

        // Si no existe, crearlo
        if (!$coupon_id) {
            $coupon = [
                'post_title'   => $coupon_code,
                'post_status'  => 'publish',
                'post_author'  => 1,
                'post_type'    => 'shop_coupon'
            ];
            $coupon_id = wp_insert_post($coupon);
        }

        // Actualizar configuración del cupón
        update_post_meta($coupon_id, 'discount_type', $discount_type);
        update_post_meta($coupon_id, 'coupon_amount', $discount_amount);
        update_post_meta($coupon_id, 'individual_use', 'yes');
        update_post_meta($coupon_id, 'usage_limit', '1');
        update_post_meta($coupon_id, 'usage_limit_per_user', '1');
        update_post_meta($coupon_id, 'apply_before_tax', 'yes');
        update_post_meta($coupon_id, 'free_shipping', 'no');
    }

    /**
     * Verificar si el usuario es elegible para el cupón de primera compra
     */
    public function is_first_purchase() {
        if (!is_user_logged_in()) return false;

        $user_id = get_current_user_id();
        $used_first_purchase = get_user_meta($user_id, '_used_first_purchase_coupon', true);
        if ($used_first_purchase) return false;

        $customer_orders = wc_get_orders([
            'customer_id' => $user_id,
            'status'      => ['wc-completed', 'wc-processing'],
            'limit'       => 1,
        ]);

        return empty($customer_orders);
    }

    /**
     * Aplicar cupón automáticamente si es primera compra
     */
    public function apply_first_purchase_coupon() {
        if (is_admin() && !defined('DOING_AJAX')) return;
        if (!WC()->cart || WC()->cart->is_empty()) return;
        if (!$this->is_first_purchase()) return;

        $coupon_code = $this->get_option('coupon_code');

        // No aplicar si ya hay otro cupón activo
        if (count(WC()->cart->get_applied_coupons()) > 0) return;

        if (!WC()->cart->has_discount($coupon_code)) {
            WC()->cart->apply_coupon($coupon_code);
        }
    }

    /**
     * Validar en el checkout que sea primera compra
     */
    public function validate_first_purchase() {
        if (!is_user_logged_in()) return;

        $coupon_code = $this->get_option('coupon_code');
        $applied_coupons = WC()->cart->get_applied_coupons();

        if (in_array($coupon_code, $applied_coupons)) {
            if (!$this->is_first_purchase()) {
                WC()->cart->remove_coupon($coupon_code);
                wc_add_notice(__('El cupón de primera compra no es válido para tu cuenta.', 'first-purchase-coupon'), 'error');
            }
        }
    }

    /**
     * Marcar que el usuario ya usó su cupón de primera compra
     */
    public function mark_first_purchase_used($order_id) {
        $order = wc_get_order($order_id);
        $user_id = $order->get_user_id();
        if (!$user_id) return;

        $coupon_code = $this->get_option('coupon_code');
        $coupons = $order->get_coupon_codes();

        if (in_array($coupon_code, $coupons)) {
            update_user_meta($user_id, '_used_first_purchase_coupon', true);
        }
    }

    /**
     * Mostrar mensaje en el carrito
     */
    public function show_first_purchase_message() {
        $coupon_code = $this->get_option('coupon_code');
        $discount_amount = $this->get_option('discount_amount');
        $discount_type = $this->get_option('discount_type');

        if ($this->is_first_purchase() && WC()->cart->has_discount($coupon_code)) {
            $message = sprintf(
                __('🎉 ¡Felicidades! Se ha aplicado tu cupón de primera compra "%s" con %s%s de descuento.', 'first-purchase-coupon'),
                esc_html($coupon_code),
                esc_html($discount_amount),
                $discount_type === 'percent' ? '%' : ' ' . get_woocommerce_currency_symbol()
            );
            wc_print_notice($message, 'success');
        }
    }

    /* ==========================================================
     * ===============   PANEL DE CONFIGURACIÓN   ===============
     * ========================================================== */

    public function add_admin_menu() {
        add_options_page(
            __('Cupón Primera Compra', 'first-purchase-coupon'),
            __('Cupón Primera Compra', 'first-purchase-coupon'),
            'manage_options',
            'first-purchase-coupon',
            [$this, 'settings_page']
        );
    }

    public function register_settings() {
        register_setting($this->option_name, $this->option_name, [$this, 'sanitize_options']);

        add_settings_section(
            'first_purchase_coupon_main',
            __('Configuración del cupón', 'first-purchase-coupon'),
            '__return_false',
            'first-purchase-coupon'
        );

        add_settings_field(
            'coupon_code',
            __('Código del cupón', 'first-purchase-coupon'),
            [$this, 'field_coupon_code'],
            'first-purchase-coupon',
            'first_purchase_coupon_main'
        );

        add_settings_field(
            'discount_amount',
            __('Porcentaje de descuento', 'first-purchase-coupon'),
            [$this, 'field_discount_amount'],
            'first-purchase-coupon',
            'first_purchase_coupon_main'
        );
    }

    public function sanitize_options($input) {
        $old = get_option($this->option_name, $this->defaults);
        $output = $this->defaults;

        $output['coupon_code'] = sanitize_text_field($input['coupon_code']);
        $output['discount_amount'] = floatval($input['discount_amount']);
        $output['discount_type'] = 'percent';

        // Si cambió el nombre o el porcentaje, actualizar el cupón
        if (
            $output['coupon_code'] !== $old['coupon_code'] ||
            $output['discount_amount'] !== $old['discount_amount']
        ) {
            add_action('updated_option', function() {
                (new First_Purchase_Coupon())->create_or_update_coupon();
            });
        }

        return $output;
    }

    public function field_coupon_code() {
        $value = esc_attr($this->get_option('coupon_code'));
        echo '<input type="text" name="'.$this->option_name.'[coupon_code]" value="'.$value.'" class="regular-text" />';
    }

    public function field_discount_amount() {
        $value = esc_attr($this->get_option('discount_amount'));
        echo '<input type="number" step="0.01" name="'.$this->option_name.'[discount_amount]" value="'.$value.'" class="small-text" /> %';
    }

    public function settings_page() {
        echo '<div class="wrap"><h1>'.esc_html__('Cupón Primera Compra', 'first-purchase-coupon').'</h1>';
        echo '<form method="post" action="options.php">';
        settings_fields($this->option_name);
        do_settings_sections('first-purchase-coupon');
        submit_button(__('Guardar cambios', 'first-purchase-coupon'));
        echo '</form></div>';
    }
}

// Inicializar el plugin
new First_Purchase_Coupon();
