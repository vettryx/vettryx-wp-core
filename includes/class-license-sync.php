<?php
/**
 * Classe: License Sync
 * Arquivo: includes/class-license-sync.php
 * Descrição: Gerencia a sincronização de licenças, grace period e heartbeat com a API v1 da VETTRYX Hub.
 * Autor: VETTRYX Tech
 */

// Segurança: Evita acesso direto ao arquivo
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Vettryx_License_Sync {

    // Constantes de configuração e opções (chaves existentes preservadas)
    const DEFAULT_HUB_URL       = 'https://hub.vettryx.com.br';
    const OPTION_HUB_URL        = 'vettryx_hub_url';
    const OPTION_LICENSE_KEY    = 'vettryx_license_key';
    const OPTION_SYNC_CACHE     = 'vettryx_sync_cache';
    const OPTION_SYNC_TIMESTAMP = 'vettryx_sync_timestamp';
    const OPTION_SYNC_ERROR     = 'vettryx_sync_last_error';
    const OPTION_LAST_HEARTBEAT = 'vettryx_last_heartbeat';
    const CRON_HOOK             = 'vettryx_sync_license_cron';
    const SYNC_INTERVAL         = 12 * HOUR_IN_SECONDS; // 12 horas
    const CACHE_DURATION        = 12 * HOUR_IN_SECONDS; // 12 horas
    const GRACE_PERIOD          = 72 * HOUR_IN_SECONDS; // 72 horas

    // Construtor
    public function __construct() {
        // Registra o evento cron para sincronização automática
        add_action( 'init', [ $this, 'schedule_cron' ] );
        add_action( self::CRON_HOOK, [ $this, 'run_scheduled_sync' ] );

        // AJAX para sincronização manual
        add_action( 'wp_ajax_vettryx_sync_license', [ $this, 'ajax_sync_license' ] );

        // Aplica permissões antes do carregamento dos módulos (admin, front-end e cron)
        add_action( 'plugins_loaded', [ $this, 'enforce_module_permissions' ], 5 );
    }

    /**
     * Agenda o evento cron para sincronização automática
     */
    public function schedule_cron() {
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time(), 'twicedaily', self::CRON_HOOK );
        }
    }

    /**
     * Executa sincronização e heartbeat no evento cron
     */
    public function run_scheduled_sync() {
        $result = $this->sync_with_hub( true );

        // Caso o sync não tenha disparado heartbeat (ex.: cache mantido), tenta heartbeat isolado se houver chave
        if ( $result === false && $this->is_within_grace_period() ) {
            $this->send_heartbeat();
        }
    }

    /**
     * Retorna a URL base configurada para a VETTRYX Hub (sem barra final)
     */
    public function get_hub_url(): string {
        if ( defined( 'VETTRYX_HUB_URL' ) && is_string( VETTRYX_HUB_URL ) && trim( VETTRYX_HUB_URL ) !== '' ) {
            return untrailingslashit( trim( VETTRYX_HUB_URL ) );
        }

        $option_url = get_option( self::OPTION_HUB_URL, '' );
        if ( is_string( $option_url ) && trim( $option_url ) !== '' ) {
            return untrailingslashit( trim( $option_url ) );
        }

        return self::DEFAULT_HUB_URL;
    }

    /**
     * Indica se a URL da Hub foi definida via constante no wp-config.php
     */
    public function is_hub_url_constant(): bool {
        return defined( 'VETTRYX_HUB_URL' ) && is_string( VETTRYX_HUB_URL ) && trim( VETTRYX_HUB_URL ) !== '';
    }

    /**
     * Indica se a chave de licença foi definida via constante no wp-config.php
     */
    public function is_license_key_constant(): bool {
        return defined( 'VETTRYX_LICENSE_KEY' ) && is_string( VETTRYX_LICENSE_KEY ) && trim( VETTRYX_LICENSE_KEY ) !== '';
    }

    /**
     * Obtém a chave de licença (constante wp-config.php tem precedência máxima)
     */
    public function get_license_key(): string {
        if ( $this->is_license_key_constant() ) {
            return trim( VETTRYX_LICENSE_KEY );
        }

        return (string) get_option( self::OPTION_LICENSE_KEY, '' );
    }

    /**
     * Retorna o User-Agent padronizado para requisições à Hub
     */
    public function get_user_agent(): string {
        $version = defined( 'VETTRYX_WP_CORE_VERSION' ) ? VETTRYX_WP_CORE_VERSION : '3.2.0';
        return 'VETTRYX-WP-Core/' . $version . '; ' . home_url();
    }

    /**
     * Retorna os dados de ambiente usados no heartbeat e no painel
     */
    public function get_environment_info(): array {
        $version = defined( 'VETTRYX_WP_CORE_VERSION' ) ? VETTRYX_WP_CORE_VERSION : '3.2.0';

        return [
            'installed_version' => $version,
            'platform_version'  => 'WP ' . get_bloginfo( 'version' ) . ' / PHP ' . PHP_VERSION,
            'environment'       => function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production',
            'site_url'          => home_url(),
            'hub_url'           => $this->get_hub_url(),
        ];
    }

    /**
     * Sincroniza a licença com a VETTRYX Hub via API v1
     *
     * @param bool $force Quando true, ignora o TTL de 12h do cache para forçar consulta à Hub.
     * @return array|false
     */
    public function sync_with_hub( bool $force = false ) {
        $license_key = $this->get_license_key();

        // Se não houver chave de licença, não faz nada
        if ( empty( $license_key ) ) {
            return false;
        }

        // Verifica o cache antes de fazer a requisição (quando não forçado)
        $cached_data     = get_option( self::OPTION_SYNC_CACHE );
        $cache_timestamp = (int) get_option( self::OPTION_SYNC_TIMESTAMP, 0 );

        if ( ! $force && ! empty( $cached_data ) && $cache_timestamp > 0 ) {
            $age = time() - $cache_timestamp;
            if ( $age < self::CACHE_DURATION ) {
                return $cached_data;
            }
        }

        $sync_url = $this->get_hub_url() . '/api/v1/licenses/sync/';

        // Faz a requisição ao Hub
        $response = wp_remote_get(
            $sync_url,
            [
                'headers'   => [
                    'Authorization' => 'Bearer ' . $license_key,
                    'Accept'        => 'application/json',
                    'User-Agent'    => $this->get_user_agent(),
                ],
                'timeout'   => 10,
                'sslverify' => true,
            ]
        );

        // Falha de rede / WP_Error: aplica Grace Period de 72h
        if ( is_wp_error( $response ) ) {
            $error_message = 'Falha de conexão com a Hub: ' . $response->get_error_message();
            return $this->handle_network_failure( $error_message, $cached_data );
        }

        $status_code = (int) wp_remote_retrieve_response_code( $response );
        $body        = wp_remote_retrieve_body( $response );
        $data        = json_decode( $body, true );

        // HTTP 401 ou 403: revogação imediata
        if ( $status_code === 401 || $status_code === 403 ) {
            $revoked_status = $status_code === 401 ? 'invalid' : 'inactive';
            $error_message  = sprintf( 'Licença rejeitada pela Hub (HTTP %d).', $status_code );

            $revoked_cache = is_array( $cached_data ) ? $cached_data : [];
            if ( ! isset( $revoked_cache['license'] ) || ! is_array( $revoked_cache['license'] ) ) {
                $revoked_cache['license'] = [];
            }
            $revoked_cache['license']['status'] = $revoked_status;
            $revoked_cache['modules_enabled']   = [];

            update_option( self::OPTION_SYNC_CACHE, $revoked_cache );
            update_option( self::OPTION_SYNC_ERROR, $error_message );
            error_log( 'VETTRYX Sync Revoked: ' . $error_message );

            return false;
        }

        // HTTP >= 500: falha temporária do servidor, aplica Grace Period de 72h
        if ( $status_code >= 500 ) {
            $error_message = sprintf( 'Erro temporário na VETTRYX Hub (HTTP %d).', $status_code );
            return $this->handle_network_failure( $error_message, $cached_data );
        }

        // Outros erros HTTP (4xx exceto 401/403)
        if ( $status_code !== 200 ) {
            $error_message = sprintf( 'Resposta inesperada da VETTRYX Hub (HTTP %d).', $status_code );
            update_option( self::OPTION_SYNC_ERROR, $error_message );
            error_log( 'VETTRYX Sync HTTP Error: ' . $status_code );
            return false;
        }

        // Valida a estrutura da resposta
        if ( ! is_array( $data ) || ! isset( $data['modules_enabled'] ) || ! is_array( $data['modules_enabled'] ) ) {
            $error_message = 'Estrutura JSON inválida retornada pela VETTRYX Hub.';
            update_option( self::OPTION_SYNC_ERROR, $error_message );
            error_log( 'VETTRYX Sync: Invalid response structure' );
            return false;
        }

        // HTTP 200 válido: salva cache, atualiza timestamp e limpa erro anterior
        update_option( self::OPTION_SYNC_CACHE, $data );
        update_option( self::OPTION_SYNC_TIMESTAMP, time() );
        delete_option( self::OPTION_SYNC_ERROR );

        // Dispara o heartbeat logo após o sync bem-sucedido
        $this->send_heartbeat();

        return $data;
    }

    /**
     * Trata falhas de rede ou HTTP >= 500 preservando o cache válido durante o grace period de 72h
     *
     * @param string $error_message
     * @param mixed  $cached_data
     * @return array|false
     */
    private function handle_network_failure( string $error_message, $cached_data ) {
        update_option( self::OPTION_SYNC_ERROR, $error_message );
        error_log( 'VETTRYX Sync Network/Server Error: ' . $error_message );

        if ( ! empty( $cached_data ) && is_array( $cached_data ) && $this->is_within_grace_period() ) {
            // Preserva o último cache válido dentro da janela de 72h
            return $cached_data;
        }

        return false;
    }

    /**
     * Envia o heartbeat de ambiente e versão instalada para a VETTRYX Hub
     */
    public function send_heartbeat(): bool {
        $license_key = $this->get_license_key();
        if ( empty( $license_key ) ) {
            return false;
        }

        $env          = $this->get_environment_info();
        $heartbeat_url = $this->get_hub_url() . '/api/v1/licenses/heartbeat/';

        $payload = [
            'installed_version' => $env['installed_version'],
            'platform_version'  => $env['platform_version'],
            'environment'       => $env['environment'],
            'site_url'          => $env['site_url'],
        ];

        $response = wp_remote_post(
            $heartbeat_url,
            [
                'headers'   => [
                    'Authorization' => 'Bearer ' . $license_key,
                    'Content-Type'  => 'application/json',
                    'Accept'        => 'application/json',
                    'User-Agent'    => $this->get_user_agent(),
                ],
                'body'      => wp_json_encode( $payload ),
                'timeout'   => 10,
                'sslverify' => true,
            ]
        );

        if ( is_wp_error( $response ) ) {
            $err = $response->get_error_message();
            update_option( self::OPTION_LAST_HEARTBEAT, [
                'timestamp' => time(),
                'success'   => false,
                'http_code' => 0,
                'error'     => $err,
            ] );
            error_log( 'VETTRYX Heartbeat Error: ' . $err );
            return false;
        }

        $status_code = (int) wp_remote_retrieve_response_code( $response );
        $success     = ( $status_code >= 200 && $status_code < 300 );

        update_option( self::OPTION_LAST_HEARTBEAT, [
            'timestamp' => time(),
            'success'   => $success,
            'http_code' => $status_code,
            'error'     => $success ? '' : sprintf( 'HTTP %d', $status_code ),
        ] );

        if ( ! $success ) {
            error_log( 'VETTRYX Heartbeat HTTP Error: ' . $status_code );
        }

        return $success;
    }

    /**
     * AJAX: Sincronização manual via painel administrativo
     */
    public function ajax_sync_license() {
        check_ajax_referer( 'vettryx_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permissão negada' ] );
        }

        // Força consulta fresca preservando cache em caso de falha de rede dentro do grace period
        $result     = $this->sync_with_hub( true );
        $last_error = $this->get_last_error();

        if ( $result === false || ! empty( $last_error ) ) {
            wp_send_json_error( [
                'message' => ! empty( $last_error ) ? $last_error : 'Erro ao sincronizar com o Hub',
            ] );
        }

        wp_send_json_success( [
            'message' => 'Sincronização concluída com sucesso',
            'data'    => $result,
        ] );
    }

    /**
     * Verifica se o último sync bem-sucedido ainda está dentro do grace period de 72h
     */
    public function is_within_grace_period(): bool {
        $last_sync = (int) get_option( self::OPTION_SYNC_TIMESTAMP, 0 );
        if ( $last_sync <= 0 ) {
            return false;
        }

        return ( time() - $last_sync ) <= self::GRACE_PERIOD;
    }

    /**
     * Verifica se a licença está ativa e válida (respeitando revogação imediata e grace period de 72h)
     */
    public function is_license_active(): bool {
        $license_key = $this->get_license_key();
        if ( empty( $license_key ) ) {
            return false;
        }

        $cache = get_option( self::OPTION_SYNC_CACHE );
        if ( empty( $cache ) || ! is_array( $cache ) ) {
            return false;
        }

        // Verifica revogação ou status inválido/inativo explícito
        $status = isset( $cache['license']['status'] ) ? strtolower( (string) $cache['license']['status'] ) : '';
        if ( in_array( $status, [ 'inactive', 'invalid', 'revoked', 'suspended', 'expired' ], true ) ) {
            return false;
        }

        // Se houver falha de rede registrada, só mantém ativa enquanto estiver dentro do grace period de 72h
        $last_error = $this->get_last_error();
        if ( ! empty( $last_error ) && ! $this->is_within_grace_period() ) {
            return false;
        }

        if ( $status !== '' ) {
            return $status === 'active';
        }

        return ! empty( $cache['modules_enabled'] );
    }

    /**
     * Obtém os módulos habilitados pela licença
     */
    public function get_enabled_modules(): array {
        $cache = get_option( self::OPTION_SYNC_CACHE );

        if ( empty( $cache ) || ! is_array( $cache ) || ! isset( $cache['modules_enabled'] ) || ! is_array( $cache['modules_enabled'] ) ) {
            return [];
        }

        return $cache['modules_enabled'];
    }

    /**
     * Verifica se um módulo está habilitado pela licença.
     * Aceita tanto o slug curto ('essential-seo') quanto o prefixado ('vettryx-wp-essential-seo').
     */
    public function is_module_enabled( string $module_slug ): bool {
        $target_normalized = self::normalize_module_slug( $module_slug );
        if ( $target_normalized === '' ) {
            return false;
        }

        // Se há falha de rede e o grace period expirou, bloqueia
        if ( ! empty( $this->get_last_error() ) && ! $this->is_within_grace_period() ) {
            return false;
        }

        $enabled_modules = $this->get_enabled_modules();

        foreach ( $enabled_modules as $module ) {
            $slug = is_array( $module ) && isset( $module['slug'] ) ? (string) $module['slug'] : ( is_string( $module ) ? $module : '' );
            if ( $slug !== '' && self::normalize_module_slug( $slug ) === $target_normalized ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Obtém os módulos disponíveis no catálogo
     */
    public function get_available_modules(): array {
        $cache = get_option( self::OPTION_SYNC_CACHE );

        if ( empty( $cache ) || ! is_array( $cache ) || ! isset( $cache['modules_available'] ) || ! is_array( $cache['modules_available'] ) ) {
            return [];
        }

        return $cache['modules_available'];
    }

    /**
     * Obtém a informação de status da licença
     */
    public function get_license_status() {
        $cache = get_option( self::OPTION_SYNC_CACHE );

        if ( empty( $cache ) || ! is_array( $cache ) || ! isset( $cache['license'] ) ) {
            return null;
        }

        return $cache['license'];
    }

    /**
     * Obtém os dados do cliente retornados pela Hub (name, uid)
     */
    public function get_client_info(): ?array {
        $cache = get_option( self::OPTION_SYNC_CACHE );

        if ( empty( $cache ) || ! is_array( $cache ) || ! isset( $cache['client'] ) || ! is_array( $cache['client'] ) ) {
            return null;
        }

        return $cache['client'];
    }

    /**
     * Obtém a última mensagem de erro de sincronização, se houver
     */
    public function get_last_error(): string {
        return (string) get_option( self::OPTION_SYNC_ERROR, '' );
    }

    /**
     * Obtém o timestamp da última sincronização bem-sucedida
     */
    public function get_last_sync_timestamp(): int {
        return (int) get_option( self::OPTION_SYNC_TIMESTAMP, 0 );
    }

    /**
     * Obtém o status do último heartbeat enviado
     */
    public function get_last_heartbeat(): array {
        $heartbeat = get_option( self::OPTION_LAST_HEARTBEAT, [] );
        return is_array( $heartbeat ) ? $heartbeat : [];
    }

    /**
     * Salva a chave de licença (quando não travada por constante no wp-config.php)
     */
    public function save_license_key( string $license_key ) {
        if ( $this->is_license_key_constant() ) {
            return $this->sync_with_hub( true );
        }

        $license_key = sanitize_text_field( $license_key );

        // Valida se é um UUID válido
        if ( ! $this->is_valid_uuid( $license_key ) ) {
            return false;
        }

        update_option( self::OPTION_LICENSE_KEY, $license_key );

        // Força sincronização imediata com a Hub
        $result = $this->sync_with_hub( true );
        if ( $result === false || ! empty( $this->get_last_error() ) ) {
            return false;
        }

        return $result;
    }

    /**
     * Valida um UUID
     */
    private function is_valid_uuid( string $uuid ): bool {
        $pattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
        return preg_match( $pattern, $uuid ) === 1;
    }

    /**
     * Aplica as permissões de módulos da licença no wp-admin, front-end e cron.
     * Respeita o grace period de 72h em caso de falha temporária de rede.
     */
    public function enforce_module_permissions() {
        $license_key = $this->get_license_key();
        if ( empty( $license_key ) ) {
            return;
        }

        $cache = get_option( self::OPTION_SYNC_CACHE );
        if ( empty( $cache ) || ! is_array( $cache ) ) {
            $this->sync_with_hub();
            $cache = get_option( self::OPTION_SYNC_CACHE );
        }

        if ( empty( $cache ) || ! is_array( $cache ) ) {
            return;
        }

        $active_modules = get_option( 'vettryx_active_modules', [] );
        if ( empty( $active_modules ) || ! is_array( $active_modules ) ) {
            return;
        }

        // Revogação imediata (401/403 ou status inativo/inválido) ou grace period de 72h expirado
        $status     = isset( $cache['license']['status'] ) ? strtolower( (string) $cache['license']['status'] ) : '';
        $is_revoked = in_array( $status, [ 'inactive', 'invalid', 'revoked', 'suspended', 'expired' ], true );
        $has_error  = ! empty( $this->get_last_error() );

        if ( $is_revoked || ( $has_error && ! $this->is_within_grace_period() ) ) {
            update_option( 'vettryx_active_modules', [] );
            return;
        }

        // Filtra os módulos ativos mantendo apenas os habilitados na licença
        $updated_modules = [];
        foreach ( $active_modules as $module_path ) {
            $module_slug = self::extract_module_slug( (string) $module_path );

            if ( $this->is_module_enabled( $module_slug ) ) {
                $updated_modules[] = $module_path;
            }
        }

        if ( count( $updated_modules ) !== count( $active_modules ) ) {
            update_option( 'vettryx_active_modules', array_values( $updated_modules ) );
        }
    }

    /**
     * Normaliza um slug de módulo removendo o prefixo 'vettryx-wp-' para comparação flexível
     */
    public static function normalize_module_slug( string $slug ): string {
        $slug = strtolower( trim( $slug ) );
        return (string) preg_replace( '/^vettryx-wp-/', '', $slug );
    }

    /**
     * Extrai o slug do módulo a partir do caminho do arquivo (método único unificado)
     * Exemplo: modules/essential-seo/vettryx-wp-essential-seo.php -> vettryx-wp-essential-seo
     */
    public static function extract_module_slug( string $module_path ): string {
        $normalized_path = str_replace( '\\', '/', $module_path );

        // Extrai o nome do arquivo do módulo (ex: vettryx-wp-essential-seo.php)
        if ( preg_match( '/modules\/[^\/]+\/(vettryx-wp-[^\/]+)\.php$/', $normalized_path, $matches ) ) {
            return $matches[1];
        }

        // Fallback: extrai a pasta do módulo para compatibilidade
        if ( preg_match( '/modules\/([^\/]+)\//', $normalized_path, $matches ) ) {
            return 'vettryx-wp-' . $matches[1];
        }

        return '';
    }
}
