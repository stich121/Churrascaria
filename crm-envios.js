/*
 * Tela de envios do CRM (crm-envios.php): conta os marcados e o custo estimado, cria o lote e manda
 * aos poucos com barra de progresso (POST "processar" em sequência). Sem JavaScript, o formulário
 * cria o lote e manda as primeiras mensagens no próprio envio; o resto sai pelo "Continuar" ou pelo cron.
 */
(function () {
    'use strict';

    var cfg = window.CrmEnviosConfig || {};
    var form = document.getElementById('crm-form-lote');
    var progresso = document.getElementById('crm-progresso');
    var barra = document.getElementById('crm-progresso-preenchido');
    var textoProgresso = document.getElementById('crm-progresso-texto');

    function avisar(mensagem, tipo) {
        var area = document.getElementById('crm-toasts');
        if (!area || !mensagem) return;
        var item = document.createElement('div');
        item.className = 'crm-toast crm-toast--' + (tipo || 'ok');
        item.setAttribute('role', tipo === 'erro' ? 'alert' : 'status');
        var corpo = document.createElement('span');
        corpo.textContent = mensagem;
        item.appendChild(corpo);
        area.appendChild(item);
        setTimeout(function () { item.classList.add('is-saindo'); }, tipo === 'erro' ? 7000 : 4000);
        setTimeout(function () { item.remove(); }, tipo === 'erro' ? 7300 : 4300);
    }

    function postar(dados) {
        var corpo = dados instanceof FormData ? dados : new FormData();
        if (!(dados instanceof FormData)) {
            Object.keys(dados).forEach(function (chave) { corpo.append(chave, dados[chave]); });
        }
        if (!corpo.has('csrf_token')) corpo.append('csrf_token', cfg.csrf || '');
        return fetch('crm-envios.php', {
            method: 'POST',
            body: corpo,
            credentials: 'same-origin',
            headers: { 'X-CRM-Ajax': '1', 'Accept': 'application/json' }
        }).then(function (resposta) {
            if (resposta.redirected) {
                window.location.reload();
                throw new Error('sessao');
            }
            return resposta.json();
        }).catch(function () {
            return { ok: false, mensagem: 'Não foi possível falar com o servidor. Confira a internet: o que já foi para a fila continua lá.' };
        });
    }

    function dinheiro(valor) {
        return 'R$ ' + valor.toFixed(2).replace('.', ',');
    }

    // ── Marcados e custo ────────────────────────────────────────────────────────
    function atualizarConta() {
        if (!form) return;
        var caixas = form.querySelectorAll('input[name="ids[]"]');
        if (!caixas.length) return;
        var preco = parseFloat(form.getAttribute('data-preco') || '0');
        var marcados = 0;
        var cobraveis = 0;
        caixas.forEach(function (caixa) {
            if (caixa.checked && !caixa.disabled) {
                marcados++;
                if (caixa.getAttribute('data-cobravel') === '1') cobraveis++;
            }
            var linha = caixa.closest('tr');
            if (linha) linha.classList.toggle('is-marcada', caixa.checked);
        });
        var campoQuantidade = document.getElementById('crm-selecionados');
        var campoCusto = document.getElementById('crm-custo-estimado');
        var botao = document.getElementById('crm-enviar-lote');
        if (campoQuantidade) campoQuantidade.textContent = marcados;
        if (campoCusto) campoCusto.textContent = dinheiro(cobraveis * preco);
        if (botao && !botao.hasAttribute('data-bloqueado')) botao.disabled = marcados === 0;
    }

    if (form) {
        var botaoEnviar = document.getElementById('crm-enviar-lote');
        if (botaoEnviar && botaoEnviar.disabled) botaoEnviar.setAttribute('data-bloqueado', '1');
        form.addEventListener('change', atualizarConta);
        document.querySelectorAll('[data-marcar]').forEach(function (botao) {
            botao.addEventListener('click', function () {
                var marcar = botao.getAttribute('data-marcar') === 'todos';
                form.querySelectorAll('input[name="ids[]"]:not(:disabled)').forEach(function (caixa) { caixa.checked = marcar; });
                atualizarConta();
            });
        });
        atualizarConta();
    }

    // ── Envio com barra de progresso ────────────────────────────────────────────
    function mostrarProgresso(feitos, total, texto) {
        if (!progresso) return;
        progresso.hidden = false;
        var porcento = total > 0 ? Math.round((feitos / total) * 100) : 0;
        if (barra) barra.style.width = Math.min(100, porcento) + '%';
        if (textoProgresso) textoProgresso.textContent = texto;
    }

    function processarLote(loteId, aoTerminar) {
        var parar = false;
        function rodada() {
            postar({ acao: 'processar', lote_id: loteId, aba: 'historico' }).then(function (resposta) {
                if (!resposta.ok || !resposta.resumo) {
                    mostrarProgresso(0, 1, resposta.mensagem || 'O envio parou. Use "Continuar" no histórico.');
                    if (aoTerminar) aoTerminar(false);
                    return;
                }
                var resumo = resposta.resumo;
                var feitos = resumo.enviado + resumo.falhou + resumo.ignorado;
                var pendentes = resposta.pendentes;
                mostrarProgresso(feitos, resumo.total, 'Enviando: ' + feitos + ' de ' + resumo.total
                    + ' (' + resumo.enviado + ' enviados' + (resumo.falhou ? ', ' + resumo.falhou + ' com falha' : '') + ')...');
                if (resposta.parado) {
                    mostrarProgresso(feitos, resumo.total, 'Pausado: ' + resposta.parado + '. ' + resumo.enviado + ' enviados até agora.');
                    if (aoTerminar) aoTerminar(true);
                    return;
                }
                if (pendentes > 0 && !parar) {
                    setTimeout(rodada, 300);
                    return;
                }
                mostrarProgresso(resumo.total, resumo.total, 'Pronto: ' + resumo.enviado + ' enviado(s)'
                    + (resumo.falhou ? ', ' + resumo.falhou + ' com falha' : '')
                    + (resumo.ignorado ? ', ' + resumo.ignorado + ' não enviado(s)' : '') + '.');
                if (aoTerminar) aoTerminar(true);
            });
        }
        window.addEventListener('beforeunload', function (evento) {
            if (!progresso || progresso.hidden || parar) return;
            if (textoProgresso && textoProgresso.textContent.indexOf('Enviando') === 0) {
                evento.preventDefault();
                evento.returnValue = '';
            }
        });
        rodada();
        return function () { parar = true; };
    }

    function irParaHistorico(loteId) {
        setTimeout(function () { window.location.href = 'crm-envios.php?aba=historico&lote=' + loteId; }, 1600);
    }

    if (form) {
        form.addEventListener('submit', function (evento) {
            evento.preventDefault();
            var botao = document.getElementById('crm-enviar-lote');
            var quantidade = document.getElementById('crm-selecionados');
            var custo = document.getElementById('crm-custo-estimado');
            if (cfg.aba !== 'campanha' && quantidade && quantidade.textContent === '0') {
                avisar('Marque quem deve receber.', 'erro');
                return;
            }
            if (cfg.aba !== 'campanha' && !window.confirm('Enviar para ' + (quantidade ? quantidade.textContent : '?') + ' pessoa(s)? Custo estimado: ' + (custo ? custo.textContent : '?') + '.')) {
                return;
            }
            if (botao) botao.disabled = true;
            mostrarProgresso(0, 1, 'Preparando a fila...');
            postar(new FormData(form)).then(function (resposta) {
                if (!resposta.ok) {
                    if (botao) botao.disabled = false;
                    if (progresso) progresso.hidden = true;
                    avisar(resposta.mensagem || 'Não deu para criar o envio.', 'erro');
                    return;
                }
                avisar(resposta.mensagem);
                processarLote(resposta.lote_id, function () { irParaHistorico(resposta.lote_id); });
            });
        });
    }

    // Histórico: continuar a fila e reenviar falhas sem sair da página.
    document.querySelectorAll('[data-continuar-lote]').forEach(function (botao) {
        botao.addEventListener('click', function () {
            botao.disabled = true;
            var loteId = botao.getAttribute('data-continuar-lote');
            processarLote(loteId, function () { irParaHistorico(loteId); });
        });
    });

    document.querySelectorAll('form[data-reenviar-lote]').forEach(function (formulario) {
        formulario.addEventListener('submit', function (evento) {
            evento.preventDefault();
            var loteId = formulario.getAttribute('data-reenviar-lote');
            postar(new FormData(formulario)).then(function (resposta) {
                if (!resposta.ok) {
                    avisar(resposta.mensagem || 'Nada para reenviar.', 'erro');
                    return;
                }
                avisar(resposta.mensagem);
                processarLote(loteId, function () { irParaHistorico(loteId); });
            });
        });
    });

    // Campanha: mostra só os campos do público escolhido.
    var publico = document.getElementById('crm-publico');
    function mostrarCamposPublico() {
        if (!publico) return;
        document.querySelectorAll('[data-publico]').forEach(function (campo) {
            var visivel = campo.getAttribute('data-publico') === publico.value;
            campo.hidden = !visivel;
            campo.querySelectorAll('input, select').forEach(function (entrada) { entrada.disabled = !visivel; });
        });
    }
    if (publico) {
        publico.addEventListener('change', mostrarCamposPublico);
        mostrarCamposPublico();
    }
})();
