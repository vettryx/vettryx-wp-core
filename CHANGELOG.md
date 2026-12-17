# Changelog

Todas as mudanças notáveis neste projeto serão documentadas neste arquivo.

O formato é baseado em [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/), e este projeto adere ao [Versionamento Semântico](https://semver.org/lang/pt-BR/).

## [3.3.4] - 2026-12-16

### Corrigido

- Corrige o parâmetro da consulta OTA em includes/class-hub-updater.php (module_slug -> module) para compatibilidade com GET /api/v1/releases/check/ na VETTRYX Hub (evitando HTTP 400).
- Corrige o cabeçalho Accept no download OTA autenticado (application/zip -> */*) em includes/class-hub-updater.php para compatibilidade com GET /api/v1/releases/<id>/download/ na VETTRYX Hub (evitando HTTP 406).

## [3.3.3] - 2026-12-16

### Segurança

- Reforçadas as proteções em `modules/architect` com nonces e verificações de permissão em `includes/meta-boxes.php` e sanitização de entradas nesse arquivo e em `includes/admin-interface.php`.

### CI/CD e empacotamento

- Automatizadas as verificações de sintaxe com `php -l` no PHP 8.2 e de Markdown com `markdownlint-cli2`.
- O empacotamento seleciona apenas arquivos de produção e verifica o `.zip` para excluir `vendor/`, `.git` e código Python/Django.
- Configurada a fila de execução com `concurrency` em `build-release.yml` para evitar builds simultâneos.
- Criados o molde central `tools/templates/module-ci.yml` e o sincronizador `tools/sync-module-ci.ps1`. Os 10 módulos adotaram `.github/workflows/ci.yml` em substituição a `notify-core.yml`.

### Padronização dos módulos

- Padronizados os cabeçalhos `Requires at least: 6.4`, `Requires PHP: 8.2` e `Text Domain` nos 10 módulos.
- Adicionados `CHANGELOG.md`, `AGENTS.md`, `.markdownlint.json` e `.markdownlint-cli2.jsonc` aos 10 módulos.
- Ajustada a formatação Markdown em `modules/cookie-manager/README.md`.

## [3.3.2] - 2026-12-15

### Corrigido

- Submódulo `modules/architect`: adiado o carregamento e registro do widget `elementor-gallery-widget.php` para dentro do hook `elementor/widgets/register` com verificação `class_exists('\Elementor\Widget_Base')` e guarda de segurança no topo do arquivo, eliminando o erro fatal `Class "Elementor\Widget_Base" not found` durante `plugins_loaded`.

## [3.3.1] - 2026-12-15

### Corrigido

- Submódulo `modules/architect`: corrigido o caminho do widget Elementor em `vettryx-wp-architect.php` para `includes/integrations/elementor-gallery-widget.php` com proteção `file_exists()` para evitar erro fatal caso o arquivo esteja ausente.
- Reforçada a validação defensiva (`is_string`, `file_exists` e `is_readable`) em `Vettryx_WP_Core::load_active_modules()` antes de carregar módulos ativos.

## [3.3.0] - 2026-12-15

### Adicionado

- Updater nativo WordPress em `includes/class-hub-updater.php` (`Vettryx_Hub_Updater`) integrado diretamente à API v1 da **VETTRYX Hub**:
  - Consulta autenticada em `GET /api/v1/releases/check/` com cache de 3 horas (`vettryx_hub_update_check_{slug}`) e metadados em `vettryx_hub_release_meta_{slug}` (12 horas).
  - Modal nativo de detalhes da release via `plugins_api` com changelog formatado de forma segura.
  - Download autenticado via `upgrader_pre_download` com validação criptográfica **SHA-256** (`X-Package-SHA256` + metadados + `hash_file('sha256')`), bloqueio imediato e telemetria `ERR` em caso de ausência, inconsistência ou divergência de assinatura.
  - Normalização automática do diretório extraído via `upgrader_source_selection`.
- Helper público `vettryx_wp_register_addon(string $plugin_file, string $module_slug, string $channel = 'stable'): void` em `includes/sdk-helpers.php` para plugins filhos standalone.
- Card **Updater OTA (SHA-256 Ativo)** na aba Licença com status de atualização pendente e botão **Verificar Atualizações Agora** conectado ao AJAX `vettryx_check_updates`.

### Alterado

- Removida a dependência do *Plugin Update Checker* (`vendor/plugin-update-checker`) e do endpoint legado `https://api.vettryx.com.br/` em `vettryx-wp-core.php`.
- `ajax_check_updates()` atualizado para usar `Vettryx_Hub_Updater::force_check()` retornando status detalhado em JSON (`update_available`, `latest_version`, `message`).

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
