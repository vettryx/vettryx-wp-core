<?php
/**
 * Classe: Telemetry
 * Arquivo: includes/class-telemetry.php
 * Descrição: Cliente de telemetria e captura de erros fatais PHP para a API v1 da VETTRYX Hub.
 * Autor: VETTRYX Tech
 */

// Segurança: Evita acesso direto ao arquivo
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Vettryx_Telemetry {

    const DEDUP_TTL = 15 * MINUTE_IN_SECONDS; // 15 minutos

    /**
     * Instância de sincronização de licença (fornece Hub URL, chave e User-Agent)
     *
     * @var Vettryx_License_Sync
     */
    private $license_sync;

    public function __construct( Vettryx_License_Sync $license_sync ) {
        $this->license_sync = $license_sync;

        // Handler automático para erros fatais PHP ocorridos dentro do plugin
        register_shutdown_function( [ $this, 'handle_fatal_error' ] );

        // Endpoint AJAX para disparo de evento INFO de teste via painel
        add_action( 'wp_ajax_vettryx_test_telemetry', [ $this, 'ajax_test_telemetry' ] );
    }

    /**
     * Envia um log/evento de telemetria para a VETTRYX Hub.
     * Não-bloqueante em falhas de rede (timeout curto de 5s).
     *
     * @param string $message     Mensagem descritiva do evento.
     * @param string $level       Nível do log (INFO, WARNING, ERROR, CRITICAL).
     * @param string $module_slug Slug do módulo de origem (padrão: vettryx-wp-core).
     * @param array  $payload     Contexto adicional serializado em JSON.
     * @return bool
     */
    public function send( string $message, string $level = 'INFO', string $module_slug = 'vettryx-wp-core', array $payload = [] ): bool {
        $license_key = $this->license_sync->get_license_key();
        if ( empty( $license_key ) ) {
            return false;
        }

        $allowed_levels = [ 'DEBUG', 'INFO', 'WARNING', 'ERR', 'ERROR', 'CRITICAL' ];
        $level          = strtoupper( trim( $level ) );
        if ( ! in_array( $level, $allowed_levels, true ) ) {
            $level = 'INFO';
        }

        $endpoint = $this->license_sync->get_hub_url() . '/api/v1/telemetry/logs/';
        $body     = [
            'message'     => $message,
            'level'       => $level,
            'module_slug' => $module_slug !== '' ? $module_slug : 'vettryx-wp-core',
            'payload'     => $payload,
            'site_url'    => home_url(),
            'version'     => defined( 'VETTRYX_WP_CORE_VERSION' ) ? VETTRYX_WP_CORE_VERSION : '3.2.0',
        ];

        $response = wp_remote_post(
            $endpoint,
            [
                'headers'   => [
                    'Authorization' => 'Bearer ' . $license_key,
                    'Content-Type'  => 'application/json',
                    'Accept'        => 'application/json',
                    'User-Agent'    => $this->license_sync->get_user_agent(),
                ],
                'body'      => wp_json_encode( $body ),
                'timeout'   => 5,
                'sslverify' => true,
            ]
        );

        if ( is_wp_error( $response ) ) {
            error_log( 'VETTRYX Telemetry Error: ' . $response->get_error_message() );
            return false;
        }

        $status_code = (int) wp_remote_retrieve_response_code( $response );
        if ( $status_code < 200 || $status_code >= 300 ) {
            error_log( 'VETTRYX Telemetry HTTP Error: ' . $status_code );
            return false;
        }

        return true;
    }

    /**
     * Captura erros fatais PHP ocorridos dentro de wp-content/plugins/vettryx-wp-core/
     * com deduplicação via transient de 15 minutos.
     */
    public function handle_fatal_error() {
        $error = error_get_last();
        if ( empty( $error ) || ! isset( $error['type'] ) ) {
            return;
        }

        $fatal_types = [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ];
        if ( ! in_array( $error['type'], $fatal_types, true ) ) {
            return;
        }

        $file = isset( $error['file'] ) ? str_replace( '\\', '/', (string) $error['file'] ) : '';
        if ( $file === '' ) {
            return;
        }

        $core_path = defined( 'VETTRYX_WP_CORE_PATH' )
            ? str_replace( '\\', '/', untrailingslashit( VETTRYX_WP_CORE_PATH ) ) . '/'
            : '';

        $is_in_plugin = ( strpos( $file, 'wp-content/plugins/vettryx-wp-core/' ) !== false )
            || ( $core_path !== '' && strpos( $file, $core_path ) === 0 );

        if ( ! $is_in_plugin ) {
            return;
        }

        // Identifica automaticamente o módulo de origem
        $module_slug = 'vettryx-wp-core';
        if ( preg_match( '#/modules/([^/]+)/#', $file, $matches ) ) {
            $module_slug = 'vettryx-wp-' . $matches[1];
        }

        $message = isset( $error['message'] ) ? (string) $error['message'] : 'Erro fatal PHP não especificado';
        $line    = isset( $error['line'] ) ? (int) $error['line'] : 0;

        // Deduplicação por 15 minutos via transient para evitar flood na Hub
        $fingerprint   = md5( $module_slug . '|' . $error['type'] . '|' . $file . '|' . $line . '|' . $message );
        $transient_key = 'vettryx_tel_err_' . $fingerprint;

        if ( get_transient( $transient_key ) ) {
            return;
        }

        set_transient( $transient_key, 1, self::DEDUP_TTL );

        $this->send(
            $message,
            'CRITICAL',
            $module_slug,
            [
                'error_type' => $error['type'],
                'file'       => $file,
                'line'       => $line,
            ]
        );
    }

    /**
     * AJAX: Dispara um evento INFO de teste para a VETTRYX Hub
     */
    public function ajax_test_telemetry() {
        check_ajax_referer( 'vettryx_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permissão negada.' ] );
        }

        if ( empty( $this->license_sync->get_license_key() ) ) {
            wp_send_json_error( [ 'message' => 'Configure uma chave de licença antes de testar a telemetria.' ] );
        }

        $env  = $this->license_sync->get_environment_info();
        $user = wp_get_current_user();

        $sent = $this->send(
            'Evento de teste de telemetria disparado pelo painel VETTRYX WP Core.',
            'INFO',
            'vettryx-wp-core',
            [
                'trigger'           => 'admin_manual_test',
                'user_login'        => $user instanceof WP_User ? $user->user_login : 'unknown',
                'installed_version' => $env['installed_version'],
                'platform_version'  => $env['platform_version'],
                'environment'       => $env['environment'],
            ]
        );

        if ( ! $sent ) {
            wp_send_json_error( [ 'message' => 'Falha ao enviar evento de telemetria para a VETTRYX Hub. Verifique a conexão e a licença.' ] );
        }

        wp_send_json_success( [ 'message' => 'Evento INFO enviado com sucesso para a VETTRYX Hub!' ] );
    }
}
