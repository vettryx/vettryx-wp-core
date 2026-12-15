/**
 * Arquivo: assets/js/admin-dashboard.js
 * Descrição: Script para o painel de administração de módulos, licença e telemetria do VETTRYX WP Core.
 * Autor: VETTRYX Tech
 */

jQuery(document).ready(function($) {

    function setStatusLabel($label, isActive) {
        if (isActive) {
            $label.text('ATIVO').removeClass('vtx-status-inactive').addClass('vtx-status-active');
        } else {
            $label.text('INATIVO').removeClass('vtx-status-active').addClass('vtx-status-inactive');
        }
    }

    // 1. Lógica do Toggle Instantâneo
    $('.vtx-module-checkbox').on('change', function() {
        let checkbox = $(this);
        let modulePath = checkbox.data('module');
        let isActive = checkbox.is(':checked');
        let statusLabel = checkbox.closest('.vtx-card-footer').find('.vtx-status-label');

        // Feedback visual imediato
        setStatusLabel(statusLabel, isActive);

        // Envia para o banco de dados via AJAX
        $.ajax({
            url: vtxCore.ajax_url,
            type: 'POST',
            data: {
                action: 'vettryx_toggle_module',
                nonce: vtxCore.nonce,
                module: modulePath,
                active: isActive
            },
            success: function(response) {
                if (!response.success) {
                    let errorMsg = response.data && response.data.message
                        ? response.data.message
                        : 'Erro de permissão ao salvar módulo.';
                    alert(errorMsg);
                    checkbox.prop('checked', !isActive);
                    setStatusLabel(statusLabel, !isActive);
                }
            },
            error: function() {
                alert('Erro de conexão ao salvar módulo.');
                checkbox.prop('checked', !isActive);
                setStatusLabel(statusLabel, !isActive);
            }
        });
    });

    // 2. Lógica dos Botões de Verificação de Atualizações (Header e Aba Licença)
    $('#vtx-check-updates-btn, .vtx-check-updates-trigger').on('click', function(e) {
        e.preventDefault();
        let btn = $(this);
        let originalHtml = btn.html();
        let feedback = $('#vtx-update-feedback');

        if (feedback.length) {
            feedback.text('').removeClass('is-success is-error');
        }

        btn.html('<span class="dashicons dashicons-update vtx-btn-icon"></span> Verificando...').prop('disabled', true);

        $.ajax({
            url: vtxCore.ajax_url,
            type: 'POST',
            data: {
                action: 'vettryx_check_updates',
                nonce: vtxCore.nonce
            },
            success: function(response) {
                if (response.success) {
                    let data = response.data || {};
                    let msg = data.message ? data.message : 'Verificação concluída.';

                    if (data.update_available) {
                        btn.html('<span class="dashicons dashicons-yes-alt vtx-btn-icon vtx-icon-success"></span> Nova versão ' + data.latest_version + '!');
                        if (feedback.length) {
                            feedback.text(msg + ' Redirecionando para Atualizações...').addClass('is-success');
                        }
                        setTimeout(function() {
                            window.location.href = 'update-core.php';
                        }, 2000);
                    } else {
                        btn.html(originalHtml).prop('disabled', false);
                        if (feedback.length) {
                            feedback.text(msg).addClass('is-success');
                        } else {
                            alert(msg);
                        }
                    }
                } else {
                    let errMsg = response.data && response.data.message
                        ? response.data.message
                        : 'Erro ao verificar atualizações.';
                    btn.html(originalHtml).prop('disabled', false);
                    if (feedback.length) {
                        feedback.text(errMsg).addClass('is-error');
                    } else {
                        alert(errMsg);
                    }
                }
            },
            error: function() {
                btn.html(originalHtml).prop('disabled', false);
                if (feedback.length) {
                    feedback.text('Erro de conexão ao consultar a VETTRYX Hub.').addClass('is-error');
                } else {
                    alert('Erro de conexão ao consultar a VETTRYX Hub.');
                }
            }
        });
    });

    // 3. Lógica do Botão de Sincronização de Licença
    $('#vtx-sync-license-btn').on('click', function(e) {
        e.preventDefault();
        let btn = $(this);

        btn.html('<span class="dashicons dashicons-update vtx-btn-icon"></span> Sincronizando...').prop('disabled', true);

        $.ajax({
            url: vtxCore.ajax_url,
            type: 'POST',
            data: {
                action: 'vettryx_sync_license',
                nonce: vtxCore.nonce
            },
            success: function(response) {
                if (response.success) {
                    btn.html('<span class="dashicons dashicons-yes-alt vtx-btn-icon vtx-icon-success"></span> Sincronizado!');
                    setTimeout(function() {
                        location.reload();
                    }, 2000);
                } else {
                    btn.html('<span class="dashicons dashicons-update vtx-btn-icon"></span> Sincronizar Agora').prop('disabled', false);
                    let errMsg = response.data && response.data.message ? response.data.message : 'Erro desconhecido';
                    alert('Erro: ' + errMsg);
                }
            },
            error: function() {
                btn.html('<span class="dashicons dashicons-update vtx-btn-icon"></span> Sincronizar Agora').prop('disabled', false);
                alert('Erro de conexão ao sincronizar a licença.');
            }
        });
    });

    // 4. Lógica do Botão de Teste de Telemetria
    $('#vtx-test-telemetry-btn').on('click', function(e) {
        e.preventDefault();
        let btn = $(this);
        let feedback = $('#vtx-telemetry-feedback');
        let originalHtml = btn.html();

        feedback.text('').removeClass('is-success is-error');
        btn.html('<span class="dashicons dashicons-megaphone vtx-btn-icon"></span> Enviando...').prop('disabled', true);

        $.ajax({
            url: vtxCore.ajax_url,
            type: 'POST',
            data: {
                action: 'vettryx_test_telemetry',
                nonce: vtxCore.nonce
            },
            success: function(response) {
                btn.html(originalHtml).prop('disabled', false);
                if (response.success) {
                    let msg = response.data && response.data.message
                        ? response.data.message
                        : 'Evento INFO enviado com sucesso!';
                    feedback.text(msg).addClass('is-success');
                } else {
                    let errMsg = response.data && response.data.message
                        ? response.data.message
                        : 'Falha ao enviar evento de telemetria.';
                    feedback.text(errMsg).addClass('is-error');
                }
            },
            error: function() {
                btn.html(originalHtml).prop('disabled', false);
                feedback.text('Erro de conexão ao testar telemetria.').addClass('is-error');
            }
        });
    });

});
