<?php
/**
 * Plugin Name:       VETTRYX WP Core
 * Plugin URI:        https://github.com/vettryx/vettryx-wp-core
 * Description:       Plugin principal da VETTRYX Tech para gerenciar os módulos contratados e garantir a conformidade com a LGPD/GDPR, além de facilitar a manutenção e atualização dos plugins internos.
 * Version:           3.3.4
 * Requires at least: 6.4
 * Requires PHP:      8.2
 * Author:            VETTRYX Tech
 * Author URI:        https://vettryx.com.br
 * Text Domain:       vettryx-wp-core
 * License:           Proprietária (Uso Comercial Exclusivo)
 */

// Segurança: Evita acesso direto ao arquivo
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Constantes fundamentais do plugin
if ( ! defined( 'VETTRYX_WP_CORE_VERSION' ) ) {
    define( 'VETTRYX_WP_CORE_VERSION', '3.3.4' );
}

if ( ! defined( 'VETTRYX_WP_CORE_FILE' ) ) {
    define( 'VETTRYX_WP_CORE_FILE', __FILE__ );
}

if ( ! defined( 'VETTRYX_WP_CORE_PATH' ) ) {
    define( 'VETTRYX_WP_CORE_PATH', plugin_dir_path( __FILE__ ) );
}

if ( ! defined( 'VETTRYX_WP_CORE_URL' ) ) {
    define( 'VETTRYX_WP_CORE_URL', plugin_dir_url( __FILE__ ) );
}

// Carrega as dependências internas e o SDK público antes dos módulos ativos
require_once VETTRYX_WP_CORE_PATH . 'includes/class-license-sync.php';
require_once VETTRYX_WP_CORE_PATH . 'includes/class-telemetry.php';
require_once VETTRYX_WP_CORE_PATH . 'includes/class-hub-updater.php';
require_once VETTRYX_WP_CORE_PATH . 'includes/sdk-helpers.php';

// Classe principal do plugin
class Vettryx_WP_Core {

    /**
     * Instância singleton do plugin
     *
     * @var Vettryx_WP_Core|null
     */
    private static $instance = null;

    // Nome da opção no banco de dados onde os módulos ativos serão salvos
    private $option_name = 'vettryx_active_modules';
    private $modules_dir;

    // Instância do Updater nativo integrado à VETTRYX Hub (com verificação SHA-256)
    private $hub_updater;

    // Instância da classe de sincronização de licenças
    private $license_sync;

    // Instância da classe de telemetria
    private $telemetry;

    /**
     * Retorna a instância singleton do VETTRYX WP Core
     */
    public static function get_instance(): Vettryx_WP_Core {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Limpa agendamentos de cron ao desativar o plugin
     */
    public static function deactivate() {
        wp_clear_scheduled_hook( Vettryx_License_Sync::CRON_HOOK );
    }

    // Construtor
    public function __construct() {
        if ( self::$instance === null ) {
            self::$instance = $this;
        }

        // Define o caminho para a pasta de módulos dentro do plugin
        $this->modules_dir = VETTRYX_WP_CORE_PATH . 'modules/';

        // Instancia sincronização de licenças, telemetria e updater nativo da Hub
        $this->license_sync = new Vettryx_License_Sync();
        $this->telemetry    = new Vettryx_Telemetry( $this->license_sync );
        $this->hub_updater  = new Vettryx_Hub_Updater( $this->license_sync );

        // 1. Carrega os módulos ativos quando o plugin é carregado (após enforce_module_permissions em prioridade 5)
        add_action( 'plugins_loaded', [ $this, 'load_active_modules' ], 10 );

        // 2. Adiciona o menu de administração para gerenciar os módulos e registra a configuração para salvar os módulos ativos
        add_action( 'admin_menu', [ $this, 'add_admin_menu' ] );
        add_action( 'admin_init', [ $this, 'save_modules_state' ] );

        // 3. Registra a conformidade com a WP Consent API (LGPD/GDPR)
        add_action( 'plugins_loaded', [ $this, 'register_consent_api' ] );

        // 4. Carrega o Design System Global da VETTRYX
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );

        // 5. Rotas AJAX para o painel dinâmico
        add_action( 'wp_ajax_vettryx_toggle_module', [ $this, 'ajax_toggle_module' ] );
        add_action( 'wp_ajax_vettryx_check_updates', [ $this, 'ajax_check_updates' ] );

        // 6. Processa o salvamento da licença
        add_action( 'admin_init', [ $this, 'process_license_save' ] );
    }

    /**
     * Retorna a instância de sincronização de licenças (usado pelo SDK)
     */
    public function get_license_sync(): Vettryx_License_Sync {
        return $this->license_sync;
    }

    /**
     * Retorna a instância de telemetria (usado pelo SDK)
     */
    public function get_telemetry(): Vettryx_Telemetry {
        return $this->telemetry;
    }

    /**
     * Retorna a instância do Updater nativo da Hub (usado pelo SDK)
     */
    public function get_hub_updater(): Vettryx_Hub_Updater {
        return $this->hub_updater;
    }

    /**
     * Carrega o CSS do UI Core e do Dashboard apenas na página do plugin
     */
    public function enqueue_admin_assets( $hook ) {
        if ( strpos( $hook, 'vettryx-core-modules' ) !== false ) {

            // 1. Carrega as variáveis do UI Core (caminho correto no submódulo src/css)
            wp_enqueue_style(
                'vtx-ui-variables',
                VETTRYX_WP_CORE_URL . 'assets/css/vettryx-ui-tokens.css',
                [],
                VETTRYX_WP_CORE_VERSION
            );

            // 2. Carrega o CSS do Dashboard
            wp_enqueue_style(
                'vtx-admin-dashboard',
                VETTRYX_WP_CORE_URL . 'assets/css/admin-dashboard.css',
                [ 'vtx-ui-variables' ],
                VETTRYX_WP_CORE_VERSION
            );

            // 3. Script do Dashboard (AJAX)
            wp_enqueue_script(
                'vtx-admin-js',
                VETTRYX_WP_CORE_URL . 'assets/js/admin-dashboard.js',
                [ 'jquery' ],
                VETTRYX_WP_CORE_VERSION,
                true
            );

            // 4. Injeta o URL do admin-ajax.php e o Nonce de segurança para o JS
            wp_localize_script( 'vtx-admin-js', 'vtxCore', [
                'ajax_url' => admin_url( 'admin-ajax.php' ),
                'nonce'    => wp_create_nonce( 'vettryx_admin_nonce' ),
            ] );
        }
    }

    /**
     * Declaração de conformidade com a WP Consent API (LGPD/GDPR)
     */
    public function register_consent_api() {
        $plugin_slug = plugin_basename( VETTRYX_WP_CORE_FILE );
        add_filter( "wp_consent_api_registered_{$plugin_slug}", '__return_true' );
    }

    /**
     * Carrega os módulos ativos listados no banco de dados (wp_options)
     */
    public function load_active_modules() {
        $active_modules = get_option( $this->option_name, [] );

        if ( ! is_array( $active_modules ) ) {
            return;
        }

        foreach ( $active_modules as $module_path ) {
            if ( ! is_string( $module_path ) || $module_path === '' ) {
                continue;
            }

            $full_path = VETTRYX_WP_CORE_PATH . ltrim( $module_path, '/\\' );
            if ( file_exists( $full_path ) && is_readable( $full_path ) ) {
                require_once $full_path;
            }
        }
    }

    /**
     * Adiciona o menu no painel de administração (wp_menu)
     */
    public function add_admin_menu() {
        $vettryx_icon = require VETTRYX_WP_CORE_PATH . 'includes/menu-icon.php';

        add_menu_page(
            'VETTRYX Tech - Módulos',
            'VETTRYX Tech',
            'manage_options',
            'vettryx-core-modules',
            [ $this, 'render_admin_page' ],
            'data:image/svg+xml;base64,' . $vettryx_icon,
            3
        );

        add_submenu_page(
            'vettryx-core-modules',
            'Painel Geral',
            'Painel',
            'manage_options',
            'vettryx-core-modules',
            [ $this, 'render_admin_page' ]
        );
    }

    /**
     * Busca os módulos disponíveis lendo os cabeçalhos dinamicamente (wp_file_data)
     */
    private function get_available_modules() {
        $modules = [];
        $dirs    = glob( $this->modules_dir . '*', GLOB_ONLYDIR );

        if ( ! $dirs ) {
            return $modules;
        }

        foreach ( $dirs as $dir ) {
            $files = glob( $dir . '/*.php' );
            if ( ! $files ) {
                continue;
            }

            foreach ( $files as $file ) {
                // O WP lê o arquivo e extrai os cabeçalhos que pedimos
                $plugin_data = get_file_data( $file, [
                    'Name'        => 'Plugin Name',
                    'Description' => 'Description',
                    'Icon'        => 'Vettryx Icon',
                ] );

                // Se encontrou o 'Name', sabemos que é o arquivo principal do módulo
                if ( ! empty( $plugin_data['Name'] ) ) {
                    $modules[] = [
                        'name' => $plugin_data['Name'],
                        'desc' => $plugin_data['Description'],
                        'icon' => ! empty( $plugin_data['Icon'] ) ? $plugin_data['Icon'] : 'dashicons-admin-plugins',
                        'path' => str_replace( VETTRYX_WP_CORE_PATH, '', $file ),
                    ];
                    break;
                }
            }
        }
        return $modules;
    }

    /**
     * AJAX: Salva o estado do módulo instantaneamente
     */
    public function ajax_toggle_module() {
        check_ajax_referer( 'vettryx_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error();
        }

        $module_path = sanitize_text_field( wp_unslash( $_POST['module'] ?? '' ) );
        $is_active   = filter_var( $_POST['active'] ?? false, FILTER_VALIDATE_BOOLEAN );

        $active_modules = get_option( $this->option_name, [] );
        if ( ! is_array( $active_modules ) ) {
            $active_modules = [];
        }

        if ( $is_active ) {
            // Verifica se há uma licença configurada
            $license_key = $this->license_sync->get_license_key();

            if ( ! empty( $license_key ) ) {
                // Extrai o slug do módulo via método unificado
                $module_slug = Vettryx_License_Sync::extract_module_slug( $module_path );

                // Verifica se o módulo está habilitado pela licença
                if ( ! $this->license_sync->is_module_enabled( $module_slug ) ) {
                    wp_send_json_error( [
                        'message' => 'Este módulo não está habilitado em sua licença. Consulte seu painel de licença para mais informações.',
                    ] );
                }
            }

            if ( ! in_array( $module_path, $active_modules, true ) ) {
                $active_modules[] = $module_path;
            }
        } else {
            $active_modules = array_values( array_diff( $active_modules, [ $module_path ] ) );
        }

        update_option( $this->option_name, $active_modules );
        wp_send_json_success();
    }

    /**
     * AJAX: Força a verificação de atualizações diretamente na VETTRYX Hub
     */
    public function ajax_check_updates() {
        check_ajax_referer( 'vettryx_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Permissão negada.' ] );
        }

        $result = $this->hub_updater->force_check();
        if ( empty( $result['success'] ) ) {
            wp_send_json_error( $result );
        }

        wp_send_json_success( $result );
    }

    /**
     * Renderiza a página de administração de módulos (wp_admin_page)
     */
    public function render_admin_page() {
        $current_tab       = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'modules';
        $active_modules    = get_option( $this->option_name, [] );
        $available_modules = $this->get_available_modules();
        ?>
        <div class="vtx-dashboard-wrap">
            <div class="vtx-dashboard-header">
                <div>
                    <h1>VETTRYX Tech</h1>
                    <p>Ative e gerencie os módulos do ecossistema para este cliente.</p>
                </div>
                <div>
                    <button type="button" id="vtx-check-updates-btn" class="button button-secondary">
                        <span class="dashicons dashicons-update vtx-btn-icon"></span> Verificar Atualizações
                    </button>
                </div>
            </div>

            <!-- Abas de Navegação -->
            <div class="vtx-tabs">
                <a href="?page=vettryx-core-modules&tab=modules" class="vtx-tab <?php echo $current_tab === 'modules' ? 'active' : ''; ?>">
                    Módulos
                </a>
                <a href="?page=vettryx-core-modules&tab=license" class="vtx-tab <?php echo $current_tab === 'license' ? 'active' : ''; ?>">
                    Licença
                </a>
            </div>

            <?php
            if ( $current_tab === 'license' ) {
                $this->render_license_tab();
            } else {
                $this->render_modules_tab( $active_modules, $available_modules );
            }
            ?>
        </div>
        <?php
    }

    /**
     * Renderiza a aba de módulos
     */
    private function render_modules_tab( $active_modules, $available_modules ) {
        ?>
        <div class="vtx-modules-grid">
            <?php foreach ( $available_modules as $module ) : ?>
                <?php
                $path      = $module['path'];
                $is_active = in_array( $path, (array) $active_modules, true );
                $name      = $module['name'];
                $desc      = $module['desc'];
                $icon      = $module['icon'];
                ?>

                <div class="vtx-module-card">
                    <div class="vtx-card-body">
                        <div class="vtx-card-icon">
                            <span class="dashicons <?php echo esc_attr( $icon ); ?>"></span>
                        </div>
                        <h3 class="vtx-card-title"><?php echo esc_html( $name ); ?></h3>
                        <p class="vtx-card-desc"><?php echo esc_html( $desc ); ?></p>
                    </div>

                    <div class="vtx-card-footer">
                        <span class="vtx-status-label <?php echo $is_active ? 'vtx-status-active' : 'vtx-status-inactive'; ?>">
                            <?php echo $is_active ? 'ATIVO' : 'INATIVO'; ?>
                        </span>

                        <label class="vtx-toggle">
                            <input type="checkbox" class="vtx-module-checkbox" data-module="<?php echo esc_attr( $path ); ?>" <?php checked( $is_active, true ); ?>>
                            <span class="vtx-toggle-slider"></span>
                        </label>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php
    }

    /**
     * Renderiza a aba de licença, cliente, heartbeat e teste de telemetria
     */
    private function render_license_tab() {
        $license_key       = $this->license_sync->get_license_key();
        $is_key_constant   = $this->license_sync->is_license_key_constant();
        $is_hub_constant   = $this->license_sync->is_hub_url_constant();
        $license_status    = $this->license_sync->get_license_status();
        $client_info       = $this->license_sync->get_client_info();
        $enabled_modules   = $this->license_sync->get_enabled_modules();
        $available_modules = $this->license_sync->get_available_modules();
        $env_info          = $this->license_sync->get_environment_info();
        $last_error        = $this->license_sync->get_last_error();
        $last_sync_ts      = $this->license_sync->get_last_sync_timestamp();
        $last_heartbeat    = $this->license_sync->get_last_heartbeat();
        $in_grace_period   = $this->license_sync->is_within_grace_period();
        $pending_release   = $this->hub_updater->get_core_pending_release();

        $status_raw   = is_array( $license_status ) && isset( $license_status['status'] ) ? (string) $license_status['status'] : '';
        $status_class = strtolower( $status_raw ) === 'active' ? 'vtx-status-active' : 'vtx-status-error';
        ?>
        <div class="vtx-license-panel">
            <h2>Configuração de Licença</h2>
            <p>Insira a chave de licença fornecida pela VETTRYX para ativar os módulos contratados e sincronizar com a VETTRYX Hub.</p>

            <?php if ( $is_key_constant ) : ?>
                <div class="vtx-license-notice vtx-license-notice--info">
                    <strong>Chave gerenciada via <code>wp-config.php</code>:</strong> a constante <code>VETTRYX_LICENSE_KEY</code> está ativa e tem precedência sobre o banco de dados.
                </div>
            <?php endif; ?>

            <?php if ( ! empty( $last_error ) ) : ?>
                <div class="vtx-license-notice vtx-license-notice--warning">
                    <strong>Aviso de sincronização:</strong> <?php echo esc_html( $last_error ); ?>
                    <?php if ( $in_grace_period ) : ?>
                        <span> (Operando em <em>grace period</em> de 72h com o último cache válido.)</span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <form method="post" class="vtx-license-form">
                <?php wp_nonce_field( 'vettryx_save_license', 'vettryx_license_nonce' ); ?>

                <table class="form-table">
                    <tr>
                        <th scope="row">
                            <label for="vettryx_license_key">Chave de Licença (UUID)</label>
                        </th>
                        <td>
                            <input
                                type="text"
                                id="vettryx_license_key"
                                name="vettryx_license_key"
                                class="vtx-license-input"
                                value="<?php echo esc_attr( $license_key ); ?>"
                                placeholder="ex: 550e8400-e29b-41d4-a716-446655440000"
                                <?php echo $is_key_constant ? 'readonly disabled' : ''; ?>
                            />
                            <p class="description">Você pode encontrar sua chave de licença no painel de controle da VETTRYX Hub.</p>
                        </td>
                    </tr>
                </table>

                <p class="vtx-license-actions">
                    <?php if ( ! $is_key_constant ) : ?>
                        <button type="submit" class="button button-primary">Salvar Licença</button>
                    <?php endif; ?>
                    <button type="button" id="vtx-sync-license-btn" class="button button-secondary">
                        <span class="dashicons dashicons-update vtx-btn-icon"></span> Sincronizar Agora
                    </button>
                    <button type="button" id="vtx-test-telemetry-btn" class="button button-secondary">
                        <span class="dashicons dashicons-megaphone vtx-btn-icon"></span> Testar Telemetria
                    </button>
                </p>
                <div id="vtx-telemetry-feedback" class="vtx-telemetry-feedback" aria-live="polite"></div>
            </form>

            <div class="vtx-info-grid">
                <?php if ( ! empty( $license_status ) ) : ?>
                    <div class="vtx-info-card vtx-info-card--highlight">
                        <h3>Status da Licença</h3>
                        <p>
                            <strong>Status:</strong>
                            <span class="<?php echo esc_attr( $status_class ); ?> vtx-status-badge">
                                <?php echo esc_html( strtoupper( $status_raw ) ); ?>
                            </span>
                        </p>
                        <?php if ( ! empty( $license_status['site_url'] ) ) : ?>
                            <p><strong>URL do Site:</strong> <?php echo esc_html( $license_status['site_url'] ); ?></p>
                        <?php endif; ?>
                        <?php if ( ! empty( $license_status['expiration_date'] ) ) : ?>
                            <p><strong>Data de Expiração:</strong> <?php echo esc_html( $license_status['expiration_date'] ); ?></p>
                        <?php endif; ?>
                        <?php if ( $last_sync_ts > 0 ) : ?>
                            <p><strong>Última Sincronização:</strong> <?php echo esc_html( wp_date( 'd/m/Y H:i:s', $last_sync_ts ) ); ?></p>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if ( ! empty( $client_info ) && ( ! empty( $client_info['name'] ) || ! empty( $client_info['uid'] ) ) ) : ?>
                    <div class="vtx-info-card">
                        <h3>Dados do Cliente</h3>
                        <?php if ( ! empty( $client_info['name'] ) ) : ?>
                            <p><strong>Cliente:</strong> <?php echo esc_html( $client_info['name'] ); ?></p>
                        <?php endif; ?>
                        <?php if ( ! empty( $client_info['uid'] ) ) : ?>
                            <p><strong>UID:</strong> <code><?php echo esc_html( $client_info['uid'] ); ?></code></p>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <div class="vtx-info-card">
                    <h3>Heartbeat &amp; Ambiente</h3>
                    <p><strong>Plataforma:</strong> <?php echo esc_html( $env_info['platform_version'] ); ?></p>
                    <p><strong>Versão do Core:</strong> <code><?php echo esc_html( $env_info['installed_version'] ); ?></code></p>
                    <p><strong>Ambiente:</strong> <code><?php echo esc_html( $env_info['environment'] ); ?></code></p>
                    <p>
                        <strong>URL da Hub:</strong> <code><?php echo esc_html( $env_info['hub_url'] ); ?></code>
                        <?php if ( $is_hub_constant ) : ?>
                            <span class="vtx-info-meta">(via <code>wp-config.php</code>)</span>
                        <?php endif; ?>
                    </p>
                    <?php if ( ! empty( $last_heartbeat['timestamp'] ) ) : ?>
                        <?php $hb_ok = ! empty( $last_heartbeat['success'] ); ?>
                        <p>
                            <strong>Último Heartbeat:</strong>
                            <span class="<?php echo $hb_ok ? 'vtx-status-active' : 'vtx-status-error'; ?> vtx-status-badge">
                                <?php echo $hb_ok ? 'OK' : 'FALHA'; ?>
                            </span>
                            <span class="vtx-info-meta">
                                (<?php echo esc_html( wp_date( 'd/m/Y H:i:s', (int) $last_heartbeat['timestamp'] ) ); ?>)
                            </span>
                        </p>
                    <?php else : ?>
                        <p><strong>Último Heartbeat:</strong> <span class="vtx-info-meta">Ainda não enviado</span></p>
                    <?php endif; ?>
                </div>

                <div class="vtx-info-card">
                    <h3>Updater OTA (SHA-256 Ativo)</h3>
                    <p>
                        <strong>Verificação Criptográfica:</strong>
                        <span class="vtx-status-active vtx-status-badge">SHA-256 ATIVO</span>
                    </p>
                    <p><strong>Versão Instalada:</strong> <code><?php echo esc_html( VETTRYX_WP_CORE_VERSION ); ?></code></p>
                    <?php if ( ! empty( $pending_release ) ) : ?>
                        <div class="vtx-license-notice vtx-license-notice--info">
                            <strong>Nova release disponível:</strong> versão <code><?php echo esc_html( $pending_release['latest_version'] ); ?></code> publicada na VETTRYX Hub.
                            <a href="<?php echo esc_url( admin_url( 'update-core.php' ) ); ?>">Atualizar agora</a>
                        </div>
                    <?php else : ?>
                        <p><strong>Status:</strong> <span class="vtx-info-meta">Nenhuma atualização pendente em cache.</span></p>
                    <?php endif; ?>
                    <p class="vtx-license-actions">
                        <button type="button" id="vtx-check-updates-license-btn" class="button button-secondary vtx-check-updates-trigger">
                            <span class="dashicons dashicons-update vtx-btn-icon"></span> Verificar Atualizações Agora
                        </button>
                    </p>
                    <div id="vtx-update-feedback" class="vtx-telemetry-feedback" aria-live="polite"></div>
                </div>
            </div>

            <?php if ( ! empty( $enabled_modules ) ) : ?>
                <div class="vtx-info-card vtx-info-card--spaced">
                    <h3>Módulos Habilitados</h3>
                    <ul class="vtx-info-list">
                        <?php foreach ( $enabled_modules as $module ) : ?>
                            <li class="vtx-info-list-item">
                                <span class="dashicons dashicons-yes vtx-icon-success"></span>
                                <strong><?php echo esc_html( $module['name'] ?? $module['slug'] ?? '' ); ?></strong>
                                <?php if ( ! empty( $module['slug'] ) ) : ?>
                                    <span class="vtx-info-meta">(<?php echo esc_html( $module['slug'] ); ?>)</span>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ( ! empty( $available_modules ) ) : ?>
                <div class="vtx-info-card vtx-info-card--spaced">
                    <h3>Módulos Disponíveis no Catálogo</h3>
                    <ul class="vtx-info-list">
                        <?php foreach ( $available_modules as $module ) : ?>
                            <li class="vtx-info-list-item">
                                <strong><?php echo esc_html( $module['name'] ?? $module['slug'] ?? '' ); ?></strong>
                                <span class="vtx-info-meta">
                                    (<?php echo esc_html( $module['slug'] ?? '' ); ?>)
                                    <?php if ( ! empty( $module['platform'] ) ) : ?>
                                        - <?php echo esc_html( $module['platform'] ); ?>
                                    <?php endif; ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Processa o salvamento da licença
     */
    public function process_license_save() {
        if ( ! isset( $_POST['vettryx_license_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['vettryx_license_nonce'] ) ), 'vettryx_save_license' ) ) {
            return;
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        if ( $this->license_sync->is_license_key_constant() ) {
            return;
        }

        if ( isset( $_POST['vettryx_license_key'] ) ) {
            $license_key = sanitize_text_field( wp_unslash( $_POST['vettryx_license_key'] ) );
            $result      = $this->license_sync->save_license_key( $license_key );

            if ( $result ) {
                add_action( 'admin_notices', function () {
                    ?>
                    <div class="notice notice-success is-dismissible">
                        <p><strong>Sucesso!</strong> Licença sincronizada com o VETTRYX Hub.</p>
                    </div>
                    <?php
                } );
            } else {
                add_action( 'admin_notices', function () {
                    ?>
                    <div class="notice notice-error is-dismissible">
                        <p><strong>Erro!</strong> Falha ao sincronizar a licença. Verifique a chave e tente novamente.</p>
                    </div>
                    <?php
                } );
            }
        }
    }

    /**
     * Registra a configuração no banco de dados (wp_options)
     */
    public function save_modules_state() {
        register_setting( 'vettryx_modules_group', $this->option_name, [
            'type'              => 'array',
            'sanitize_callback' => [ $this, 'sanitize_modules_array' ],
        ] );
    }

    /**
     * Função de sanitização (sanitize_text_field)
     */
    public function sanitize_modules_array( $input ) {
        if ( ! is_array( $input ) ) {
            return [];
        }
        return array_map( 'sanitize_text_field', $input );
    }
}

// Registra a limpeza do cron na desativação do plugin
register_deactivation_hook( __FILE__, [ 'Vettryx_WP_Core', 'deactivate' ] );

// Inicializa o plugin (singleton)
Vettryx_WP_Core::get_instance();
