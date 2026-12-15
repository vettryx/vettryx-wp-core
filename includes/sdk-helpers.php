<?php
/**
 * Arquivo: includes/sdk-helpers.php
 * Descrição: Funções públicas globais (SDK) expostas pelo VETTRYX WP Core para módulos e addons filhos.
 * Autor: VETTRYX Tech
 */

// Segurança: Evita acesso direto ao arquivo
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'vettryx_wp_core' ) ) {
    /**
     * Retorna a instância singleton do VETTRYX WP Core.
     *
     * @return Vettryx_WP_Core
     */
    function vettryx_wp_core(): Vettryx_WP_Core {
        return Vettryx_WP_Core::get_instance();
    }
}

if ( ! function_exists( 'vettryx_wp_is_license_active' ) ) {
    /**
     * Verifica se a licença da instalação está ativa na VETTRYX Hub.
     *
     * @return bool
     */
    function vettryx_wp_is_license_active(): bool {
        return vettryx_wp_core()->get_license_sync()->is_license_active();
    }
}

if ( ! function_exists( 'vettryx_wp_is_module_enabled' ) ) {
    /**
     * Verifica se um módulo específico está habilitado pela licença atual.
     * Aceita tanto slug curto ('essential-seo') quanto prefixado ('vettryx-wp-essential-seo').
     *
     * @param string $module_slug
     * @return bool
     */
    function vettryx_wp_is_module_enabled( string $module_slug ): bool {
        return vettryx_wp_core()->get_license_sync()->is_module_enabled( $module_slug );
    }
}

if ( ! function_exists( 'vettryx_wp_telemetry' ) ) {
    /**
     * Envia um evento de telemetria/log estruturado para a VETTRYX Hub.
     *
     * @param string $message
     * @param string $level
     * @param string $module_slug
     * @param array  $context
     * @return bool
     */
    function vettryx_wp_telemetry( string $message, string $level = 'INFO', string $module_slug = 'vettryx-wp-core', array $context = [] ): bool {
        return vettryx_wp_core()->get_telemetry()->send( $message, $level, $module_slug, $context );
    }
}
