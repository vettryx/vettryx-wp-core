# Changelog

Todas as mudanças notáveis neste projeto serão documentadas neste arquivo.

O formato é baseado em [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/), e este projeto adere ao [Versionamento Semântico](https://semver.org/lang/pt-BR/).

## [3.2.0] - 2026-12-15

### Adicionado
- Constantes globais do plugin em `vettryx-wp-core.php`: `VETTRYX_WP_CORE_VERSION`, `VETTRYX_WP_CORE_FILE`, `VETTRYX_WP_CORE_PATH` e `VETTRYX_WP_CORE_URL`.
- Integração completa com a API v1 da **VETTRYX Hub** em `includes/class-license-sync.php`:
  - Suporte às constantes `VETTRYX_HUB_URL` e `VETTRYX_LICENSE_KEY` via `wp-config.php` (com fallback retrocompatível para `wp_options`).
  - Revogação imediata em respostas HTTP `401`/`403` e *grace period* de 72 horas em falhas de rede ou HTTP `>= 500`.
  - Envio automático de *heartbeat* (`POST /api/v1/licenses/heartbeat/`) após sincronização bem-sucedida e no cron.
  - Enforcement global de permissões de módulos em `plugins_loaded` (wp-admin, front-end e cron) e limpeza do cron via `register_deactivation_hook`.
- Cliente de telemetria (`includes/class-telemetry.php`) com envio para `POST /api/v1/telemetry/logs/`, captura automática de erros fatais PHP dentro do plugin com deduplicação via transient de 15 minutos e endpoint AJAX `vettryx_test_telemetry`.
- SDK público (`includes/sdk-helpers.php`) com funções globais seguras (`vettryx_wp_core()`, `vettryx_wp_is_license_active()`, `vettryx_wp_is_module_enabled()`, `vettryx_wp_telemetry()`).
- Exibição de dados do cliente (`client.name`, `client.uid`), status do *heartbeat*/ambiente e botão **Testar Telemetria** na aba Licença do painel.
- Publicação automática da release na VETTRYX Hub via `.github/workflows/build-release.yml`.

### Alterado
- `User-Agent` das requisições HTTP atualizado para `VETTRYX-WP-Core/<versão>; <home_url>`.
- Normalização unificada de slugs de módulos em `Vettryx_License_Sync`, aceitando slugs curtos (`essential-seo`) e prefixados (`vettryx-wp-essential-seo`).
- Todos os estilos inline do painel administrativo extraídos para classes semânticas em `assets/css/admin-dashboard.css`.
- `README.md` atualizado para listar todos os 10 módulos gerenciados pelo Core.

### Corrigido
- Caminho do arquivo de variáveis do Design System em `enqueue_admin_assets()` corrigido para `assets/vettryx-ui-core/src/css/base/variables.css`.

## [3.1.5] - 2026-04-09

### Alterado
- Versão anterior estável com sincronização inicial de licenças e atualização automática dos submódulos via GitHub Actions.
