<?php
/**
 * Classe: Hub Updater
 * Arquivo: includes/class-hub-updater.php
 * Descrição: Updater nativo WordPress integrado à API v1 da VETTRYX Hub com download autenticado e validação criptográfica SHA-256.
 * Autor: VETTRYX Tech
 */

// Segurança: Evita acesso direto ao arquivo
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Vettryx_Hub_Updater {

    const UPDATE_CHECK_TTL       = 3 * HOUR_IN_SECONDS;  // 3 horas
    const RELEASE_META_TTL       = 12 * HOUR_IN_SECONDS; // 12 horas
    const CHECK_TRANSIENT_PREFIX = 'vettryx_hub_update_check_';
    const META_TRANSIENT_PREFIX  = 'vettryx_hub_release_meta_';

    /**
     * Instância de sincronização de licença
     *
     * @var Vettryx_License_Sync
     */
    private $license_sync;

    /**
     * Plugins gerenciados indexados por plugin_basename
     *
     * @var array<string, array<string, string>>
     */
    private $plugins = [];

    public function __construct( Vettryx_License_Sync $license_sync ) {
        $this->license_sync = $license_sync;

        // Registra automaticamente o próprio VETTRYX WP Core
        $this->register_plugin(
            VETTRYX_WP_CORE_FILE,
            'vettryx-wp-core',
            VETTRYX_WP_CORE_VERSION,
            'stable'
        );

        // Hooks nativos do sistema de atualização do WordPress
        add_filter( 'pre_set_site_transient_update_plugins', [ $this, 'check_for_updates' ] );
        add_filter( 'plugins_api', [ $this, 'plugin_information' ], 20, 3 );
        add_filter( 'upgrader_pre_download', [ $this, 'authenticated_download_with_sha256' ], 10, 4 );
        add_filter( 'upgrader_source_selection', [ $this, 'normalize_extracted_directory' ], 10, 4 );
    }

    /**
     * Registra um plugin gerenciado pelo updater da VETTRYX Hub
     */
    public function register_plugin( string $plugin_file, string $module_slug, string $version, string $channel = 'stable' ): void {
        $plugin_basename = plugin_basename( $plugin_file );
        $headers         = file_exists( $plugin_file )
            ? get_file_data( $plugin_file, [ 'Name' => 'Plugin Name', 'Description' => 'Description' ] )
            : [];

        $this->plugins[ $plugin_basename ] = [
            'plugin_file'     => $plugin_file,
            'plugin_basename' => $plugin_basename,
            'slug'            => sanitize_key( $module_slug ),
            'version'         => trim( $version ),
            'channel'         => sanitize_key( $channel ) ?: 'stable',
            'name'            => ! empty( $headers['Name'] ) ? $headers['Name'] : $module_slug,
            'description'     => ! empty( $headers['Description'] ) ? $headers['Description'] : '',
        ];
    }

    /**
     * Retorna a lista de plugins registrados
     */
    public function get_registered_plugins(): array {
        return $this->plugins;
    }

    /**
     * Consulta a VETTRYX Hub e injeta atualizações disponíveis no transient nativo do WordPress
     *
     * @param mixed $transient
     * @return mixed
     */
    public function check_for_updates( $transient ) {
        if ( ! is_object( $transient ) ) {
            return $transient;
        }

        // Não interfere quando não há licença configurada ou ativa
        if ( empty( $this->license_sync->get_license_key() ) || ! $this->license_sync->is_license_active() ) {
            return $transient;
        }

        $force = isset( $_GET['force-check'] ) && (string) $_GET['force-check'] === '1';

        foreach ( $this->plugins as $plugin_basename => $plugin ) {
            $release = $this->fetch_release_check( $plugin, $force );
            if ( ! is_array( $release ) ) {
                continue;
            }

            $latest_version = isset( $release['latest_version'] ) ? (string) $release['latest_version'] : '';
            $has_update     = ! empty( $release['update_available'] )
                && $latest_version !== ''
                && version_compare( $latest_version, $plugin['version'], '>' );

            if ( $has_update ) {
                $item = (object) [
                    'id'          => 'vettryx-hub/' . $plugin['slug'],
                    'slug'        => $plugin['slug'],
                    'plugin'      => $plugin_basename,
                    'new_version' => $latest_version,
                    'url'         => 'https://vettryx.com.br',
                    'package'     => (string) ( $release['download_url'] ?? '' ),
                    'requires'    => (string) ( $release['min_platform_version'] ?? '6.4' ),
                    'icons'       => $this->get_plugin_icons(),
                    'banners'     => isset( $release['banners'] ) && is_array( $release['banners'] ) ? $release['banners'] : [],
                ];

                $transient->response[ $plugin_basename ] = $item;
                if ( isset( $transient->no_update[ $plugin_basename ] ) ) {
                    unset( $transient->no_update[ $plugin_basename ] );
                }
            } else {
                if ( isset( $transient->response[ $plugin_basename ] ) ) {
                    unset( $transient->response[ $plugin_basename ] );
                }

                $transient->no_update[ $plugin_basename ] = (object) [
                    'id'          => 'vettryx-hub/' . $plugin['slug'],
                    'slug'        => $plugin['slug'],
                    'plugin'      => $plugin_basename,
                    'new_version' => $plugin['version'],
                    'url'         => 'https://vettryx.com.br',
                    'package'     => '',
                    'icons'       => $this->get_plugin_icons(),
                ];
            }
        }

        return $transient;
    }

    /**
     * Consulta o endpoint /api/v1/releases/check/ com cache de 3 horas
     *
     * @param array $plugin
     * @param bool  $force
     * @return array|false
     */
    public function fetch_release_check( array $plugin, bool $force = false ) {
        $license_key = $this->license_sync->get_license_key();
        if ( empty( $license_key ) ) {
            return false;
        }

        $slug          = $plugin['slug'];
        $transient_key = self::CHECK_TRANSIENT_PREFIX . $slug;

        if ( ! $force ) {
            $cached = get_transient( $transient_key );
            if ( is_array( $cached ) ) {
                return $cached;
            }
        }

        $hub_url = untrailingslashit( $this->license_sync->get_hub_url() );
        $url     = add_query_arg(
            [
                'module_slug'     => $slug,
                'current_version' => $plugin['version'],
                'channel'         => $plugin['channel'],
            ],
            $hub_url . '/api/v1/releases/check/'
        );

        $response = wp_remote_get(
            $url,
            [
                'headers'   => [
                    'Authorization' => 'Bearer ' . $license_key,
                    'Accept'        => 'application/json',
                    'User-Agent'    => $this->license_sync->get_user_agent(),
                ],
                'timeout'   => 15,
                'sslverify' => true,
            ]
        );

        if ( is_wp_error( $response ) ) {
            error_log( 'VETTRYX Updater Check Error (' . $slug . '): ' . $response->get_error_message() );
            return false;
        }

        $status_code = (int) wp_remote_retrieve_response_code( $response );
        if ( $status_code !== 200 ) {
            error_log( 'VETTRYX Updater Check HTTP Error (' . $slug . '): ' . $status_code );
            return false;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $data ) ) {
            error_log( 'VETTRYX Updater Check Invalid JSON (' . $slug . ')' );
            return false;
        }

        // Normaliza download_url caso venha relativa da Hub
        if ( ! empty( $data['download_url'] ) && is_string( $data['download_url'] ) ) {
            $download_url = trim( $data['download_url'] );
            if ( strpos( $download_url, 'http://' ) !== 0 && strpos( $download_url, 'https://' ) !== 0 ) {
                $download_url = $hub_url . '/' . ltrim( $download_url, '/' );
            }
            $data['download_url'] = $download_url;
        }

        $data['checked_at'] = time();

        // Salva o cache da consulta por 3 horas
        set_transient( $transient_key, $data, self::UPDATE_CHECK_TTL );

        // Se há atualização válida, persiste metadados completos (incluindo sha256) por 12 horas
        $latest_version = isset( $data['latest_version'] ) ? (string) $data['latest_version'] : '';
        if ( ! empty( $data['update_available'] ) && $latest_version !== '' && version_compare( $latest_version, $plugin['version'], '>' ) ) {
            $meta = [
                'slug'                 => $slug,
                'latest_version'       => $latest_version,
                'download_url'         => (string) ( $data['download_url'] ?? '' ),
                'sha256'               => (string) ( $data['sha256'] ?? '' ),
                'changelog'            => (string) ( $data['changelog'] ?? '' ),
                'min_platform_version' => (string) ( $data['min_platform_version'] ?? '6.4' ),
                'published_at'         => (string) ( $data['published_at'] ?? '' ),
                'checked_at'           => time(),
            ];
            set_transient( self::META_TRANSIENT_PREFIX . $slug, $meta, self::RELEASE_META_TTL );
        } else {
            delete_transient( self::META_TRANSIENT_PREFIX . $slug );
        }

        return $data;
    }

    /**
     * Força verificação imediata limpando transients de cache e atualizando o WordPress
     */
    public function force_check(): array {
        if ( empty( $this->license_sync->get_license_key() ) ) {
            return [
                'success'          => false,
                'update_available' => false,
                'current_version'  => VETTRYX_WP_CORE_VERSION,
                'latest_version'   => VETTRYX_WP_CORE_VERSION,
                'message'          => 'Configure uma chave de licença válida antes de verificar atualizações na VETTRYX Hub.',
            ];
        }

        if ( ! $this->license_sync->is_license_active() ) {
            return [
                'success'          => false,
                'update_available' => false,
                'current_version'  => VETTRYX_WP_CORE_VERSION,
                'latest_version'   => VETTRYX_WP_CORE_VERSION,
                'message'          => 'A licença atual não está ativa. Sincronize a licença antes de verificar atualizações.',
            ];
        }

        // Limpa transients de cache de todos os plugins gerenciados
        foreach ( $this->plugins as $plugin ) {
            delete_transient( self::CHECK_TRANSIENT_PREFIX . $plugin['slug'] );
        }

        // Executa verificação fresca para o Core
        $core_basename = plugin_basename( VETTRYX_WP_CORE_FILE );
        $core_plugin   = $this->plugins[ $core_basename ] ?? null;
        $core_result   = $core_plugin ? $this->fetch_release_check( $core_plugin, true ) : false;

        // Dispara atualização do transient nativo do WordPress
        delete_site_transient( 'update_plugins' );
        if ( ! function_exists( 'wp_update_plugins' ) ) {
            require_once ABSPATH . 'wp-includes/update.php';
        }
        wp_update_plugins();

        if ( $core_result === false ) {
            return [
                'success'          => false,
                'update_available' => false,
                'current_version'  => VETTRYX_WP_CORE_VERSION,
                'latest_version'   => VETTRYX_WP_CORE_VERSION,
                'message'          => 'Não foi possível consultar a VETTRYX Hub no momento. Tente novamente em instantes.',
            ];
        }

        $latest_version = isset( $core_result['latest_version'] ) ? (string) $core_result['latest_version'] : VETTRYX_WP_CORE_VERSION;
        $has_update     = ! empty( $core_result['update_available'] )
            && version_compare( $latest_version, VETTRYX_WP_CORE_VERSION, '>' );

        return [
            'success'          => true,
            'update_available' => $has_update,
            'current_version'  => VETTRYX_WP_CORE_VERSION,
            'latest_version'   => $latest_version,
            'message'          => $has_update
                ? sprintf( 'Nova versão %s disponível na VETTRYX Hub!', $latest_version )
                : sprintf( 'VETTRYX WP Core já está atualizado na versão %s.', VETTRYX_WP_CORE_VERSION ),
        ];
    }

    /**
     * Retorna os metadados em cache de uma atualização pendente do Core (sem requisição HTTP)
     */
    public function get_core_pending_release(): ?array {
        $meta = get_transient( self::META_TRANSIENT_PREFIX . 'vettryx-wp-core' );
        if ( ! is_array( $meta ) || empty( $meta['latest_version'] ) ) {
            return null;
        }

        if ( ! version_compare( (string) $meta['latest_version'], VETTRYX_WP_CORE_VERSION, '>' ) ) {
            return null;
        }

        return $meta;
    }

    /**
     * Modal nativo de detalhes do plugin ("Ver detalhes da versão") via plugins_api
     *
     * @param mixed  $result
     * @param string $action
     * @param object $args
     * @return mixed
     */
    public function plugin_information( $result, $action, $args ) {
        if ( $action !== 'plugin_information' || ! is_object( $args ) || empty( $args->slug ) ) {
            return $result;
        }

        $plugin = $this->find_plugin_by_slug( (string) $args->slug );
        if ( $plugin === null ) {
            return $result;
        }

        $meta = get_transient( self::META_TRANSIENT_PREFIX . $plugin['slug'] );
        if ( ! is_array( $meta ) ) {
            $check = $this->fetch_release_check( $plugin, false );
            $meta  = is_array( $check ) ? $check : [];
        }

        $changelog_raw  = ! empty( $meta['changelog'] ) ? (string) $meta['changelog'] : 'Nenhuma nota de versão informada.';
        $changelog_html = wp_kses_post( nl2br( esc_html( $changelog_raw ) ) );
        $description    = ! empty( $plugin['description'] )
            ? wp_kses_post( nl2br( esc_html( $plugin['description'] ) ) )
            : 'Plugin oficial do ecossistema VETTRYX Tech distribuído via VETTRYX Hub.';

        return (object) [
            'name'          => $plugin['name'],
            'slug'          => $plugin['slug'],
            'version'       => (string) ( $meta['latest_version'] ?? $plugin['version'] ),
            'author'        => '<a href="https://vettryx.com.br" target="_blank" rel="noopener noreferrer">VETTRYX Tech</a>',
            'homepage'      => 'https://vettryx.com.br',
            'requires'      => (string) ( $meta['min_platform_version'] ?? '6.4' ),
            'last_updated'  => (string) ( $meta['published_at'] ?? '' ),
            'download_link' => (string) ( $meta['download_url'] ?? '' ),
            'icons'         => $this->get_plugin_icons(),
            'sections'      => [
                'description' => $description,
                'changelog'   => $changelog_html,
            ],
        ];
    }

    /**
     * Intercepta downloads da VETTRYX Hub para autenticar via Bearer Token e validar integridade SHA-256
     *
     * @param bool|string|WP_Error $reply
     * @param string               $package
     * @param WP_Upgrader          $upgrader
     * @param array                $hook_extra
     * @return bool|string|WP_Error
     */
    public function authenticated_download_with_sha256( $reply, $package, $upgrader, $hook_extra = [] ) {
        if ( ! is_string( $package ) || $package === '' ) {
            return $reply;
        }

        $hub_releases_prefix = untrailingslashit( $this->license_sync->get_hub_url() ) . '/api/v1/releases/';
        if ( strpos( $package, $hub_releases_prefix ) !== 0 ) {
            // Não é um download da VETTRYX Hub: mantém fluxo padrão do WordPress
            return $reply;
        }

        $license_key = $this->license_sync->get_license_key();
        if ( empty( $license_key ) ) {
            return new WP_Error(
                'vettryx_missing_license',
                'Download bloqueado: nenhuma chave de licença VETTRYX configurada.'
            );
        }

        $slug = $this->resolve_slug_for_download( $package, is_array( $hook_extra ) ? $hook_extra : [] );

        if ( ! function_exists( 'wp_tempnam' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        $tmp_file = wp_tempnam( $package );
        if ( ! $tmp_file ) {
            return new WP_Error(
                'vettryx_temp_file_error',
                'Não foi possível criar arquivo temporário para o download da atualização.'
            );
        }

        $response = wp_remote_get(
            $package,
            [
                'timeout'   => 60,
                'stream'    => true,
                'filename'  => $tmp_file,
                'sslverify' => true,
                'headers'   => [
                    'Authorization' => 'Bearer ' . $license_key,
                    'Accept'        => 'application/zip',
                    'User-Agent'    => $this->license_sync->get_user_agent(),
                ],
            ]
        );

        if ( is_wp_error( $response ) ) {
            @unlink( $tmp_file );
            return $response;
        }

        $status_code = (int) wp_remote_retrieve_response_code( $response );
        if ( $status_code !== 200 ) {
            @unlink( $tmp_file );
            return new WP_Error(
                'vettryx_download_http_error',
                sprintf( 'Falha ao baixar atualização da VETTRYX Hub (HTTP %d).', $status_code )
            );
        }

        // Lê assinatura SHA-256 do header HTTP e do transient de metadados da release
        $header_sha256 = trim( (string) wp_remote_retrieve_header( $response, 'x-package-sha256' ) );
        $meta          = get_transient( self::META_TRANSIENT_PREFIX . $slug );
        $meta_sha256   = is_array( $meta ) && ! empty( $meta['sha256'] ) ? trim( (string) $meta['sha256'] ) : '';

        // Verifica inconsistência entre header e metadados ou ausência total de assinatura
        $both_present_and_divergent = ( $header_sha256 !== '' && $meta_sha256 !== '' )
            && ! hash_equals( strtolower( $header_sha256 ), strtolower( $meta_sha256 ) );

        $expected_sha256 = $header_sha256 !== '' ? $header_sha256 : $meta_sha256;

        if ( $both_present_and_divergent || $expected_sha256 === '' ) {
            @unlink( $tmp_file );
            if ( function_exists( 'vettryx_wp_telemetry' ) ) {
                vettryx_wp_telemetry(
                    'Atualização bloqueada: assinatura SHA-256 ausente ou inconsistente.',
                    'ERR',
                    $slug,
                    [
                        'header_sha256' => $header_sha256,
                        'meta_sha256'   => $meta_sha256,
                        'package'       => $package,
                    ]
                );
            }

            return new WP_Error(
                'vettryx_missing_sha256',
                'Atualização bloqueada: assinatura SHA-256 ausente ou inconsistente.'
            );
        }

        // Calcula o hash criptográfico real do arquivo baixado
        $actual_sha256 = hash_file( 'sha256', $tmp_file );
        if ( ! is_string( $actual_sha256 ) || ! hash_equals( strtolower( trim( $expected_sha256 ) ), strtolower( $actual_sha256 ) ) ) {
            @unlink( $tmp_file );
            if ( function_exists( 'vettryx_wp_telemetry' ) ) {
                vettryx_wp_telemetry(
                    'Falha de integridade SHA-256 no download da release.',
                    'ERR',
                    $slug,
                    [
                        'expected' => strtolower( trim( $expected_sha256 ) ),
                        'actual'   => strtolower( (string) $actual_sha256 ),
                    ]
                );
            }

            return new WP_Error(
                'vettryx_sha256_mismatch',
                'Falha de integridade: o hash SHA-256 do pacote não confere.'
            );
        }

        // Assinatura válida: retorna o caminho temporário para o WordPress extrair o ZIP
        return $tmp_file;
    }

    /**
     * Garante que a pasta extraída do ZIP corresponda exatamente ao diretório do plugin gerenciado
     *
     * @param string|WP_Error $source
     * @param string          $remote_source
     * @param WP_Upgrader     $upgrader
     * @param array           $hook_extra
     * @return string|WP_Error
     */
    public function normalize_extracted_directory( $source, $remote_source, $upgrader, $hook_extra = [] ) {
        if ( is_wp_error( $source ) || ! is_array( $hook_extra ) || empty( $hook_extra['plugin'] ) ) {
            return $source;
        }

        $plugin_basename = (string) $hook_extra['plugin'];
        if ( ! isset( $this->plugins[ $plugin_basename ] ) ) {
            return $source;
        }

        $expected_dir = dirname( $plugin_basename );
        if ( $expected_dir === '.' || $expected_dir === '' ) {
            return $source;
        }

        $corrected_source = trailingslashit( $remote_source ) . trailingslashit( $expected_dir );
        if ( untrailingslashit( $source ) === untrailingslashit( $corrected_source ) ) {
            return $source;
        }

        global $wp_filesystem;
        if ( $wp_filesystem && $wp_filesystem->move( $source, $corrected_source, true ) ) {
            return $corrected_source;
        }

        if ( @rename( untrailingslashit( $source ), untrailingslashit( $corrected_source ) ) ) {
            return $corrected_source;
        }

        return new WP_Error(
            'vettryx_rename_source_failed',
            sprintf( 'Não foi possível normalizar o diretório extraído para "%s".', $expected_dir )
        );
    }

    /**
     * Busca plugin registrado pelo slug
     */
    private function find_plugin_by_slug( string $slug ): ?array {
        foreach ( $this->plugins as $plugin ) {
            if ( $plugin['slug'] === $slug ) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * Identifica o slug do plugin correspondente a um download da Hub
     */
    private function resolve_slug_for_download( string $package, array $hook_extra ): string {
        if ( ! empty( $hook_extra['plugin'] ) && isset( $this->plugins[ $hook_extra['plugin'] ] ) ) {
            return $this->plugins[ $hook_extra['plugin'] ]['slug'];
        }

        foreach ( $this->plugins as $plugin ) {
            $meta = get_transient( self::META_TRANSIENT_PREFIX . $plugin['slug'] );
            if ( is_array( $meta ) && ! empty( $meta['download_url'] ) && $meta['download_url'] === $package ) {
                return $plugin['slug'];
            }
        }

        return 'vettryx-wp-core';
    }

    /**
     * Retorna os ícones oficiais do ecossistema VETTRYX
     */
    private function get_plugin_icons(): array {
        return [
            '1x' => VETTRYX_WP_CORE_URL . 'assets/icon-128x128.png',
            '2x' => VETTRYX_WP_CORE_URL . 'assets/icon-256x256.png',
        ];
    }
}
