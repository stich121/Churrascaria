/*
 * Comportamento da tela do CRM (crm.php). Recebe a configuração em window.CrmConfig.
 * - Envia mensagem, nota, modelo e etiqueta sem recarregar (POST com o cabeçalho X-CRM-Ajax: 1, resposta em JSON).
 * - Atualiza lista e conversa sozinho (5 s com a aba à vista, 15 s escondida), comparando uma assinatura (md5)
 *   do HTML do servidor: o innerHTML da tela nunca é igual ao texto recebido.
 * - Rascunho por conversa no navegador, respostas rápidas com variáveis, modelos já preenchidos, contagem do
 *   prazo de 24 h, avisos com som/notificação e atalhos de teclado.
 * Sem JavaScript, tudo continua funcionando com POST comum.
 */
(function () {
    'use strict';

    var cfg = window.CrmConfig || {};
    document.documentElement.classList.add('crm-js');

    var layout = document.getElementById('crm-layout');
    var lista = document.getElementById('crm-lista');
    var mensagens = document.getElementById('crm-mensagens');
    var formEnvio = document.getElementById('crm-form-envio');
    var texto = document.getElementById('crm-texto');
    var caixaRespostas = document.getElementById('crm-respostas-rapidas');
    var contador = document.getElementById('crm-contador');
    var deslocamentoRelogio = (cfg.agoraServidor || Date.now()) - Date.now();
    var chaveRascunho = cfg.conversaId ? 'crm:rascunho:' + cfg.conversaId : null;

    var ROTULOS_FONTE = {
        primeiro_nome: 'primeiro nome', nome: 'nome completo', saudacao: 'saudação', churrascaria: 'churrascaria',
        data_extenso: 'dia da reserva', data: 'data da reserva', dia_semana: 'dia da semana', hora: 'hora da reserva',
        pessoas: 'nº de pessoas', atendente: 'quem envia', fixo: 'texto fixo'
    };

    function guardar(chave, valor) {
        try {
            if (valor === null) { localStorage.removeItem(chave); } else { localStorage.setItem(chave, valor); }
        } catch (e) { /* navegação privada: segue sem guardar */ }
    }

    function lerGuardado(chave) {
        try { return localStorage.getItem(chave); } catch (e) { return null; }
    }

    // ── Avisos rápidos na tela ──────────────────────────────────────────────────
    function avisar(mensagem, tipo) {
        var area = document.getElementById('crm-toasts');
        if (!area || !mensagem) return;
        var item = document.createElement('div');
        item.className = 'crm-toast crm-toast--' + (tipo || 'ok');
        item.setAttribute('role', tipo === 'erro' ? 'alert' : 'status');
        var icone = document.createElement('i');
        icone.className = 'fa-solid ' + (tipo === 'erro' ? 'fa-triangle-exclamation' : (tipo === 'info' ? 'fa-comment-dots' : 'fa-circle-check'));
        icone.setAttribute('aria-hidden', 'true');
        var corpo = document.createElement('span');
        corpo.textContent = mensagem;
        item.appendChild(icone);
        item.appendChild(corpo);
        area.appendChild(item);
        var tempo = tipo === 'erro' ? 6500 : 3500;
        setTimeout(function () { item.classList.add('is-saindo'); }, tempo);
        setTimeout(function () { item.remove(); }, tempo + 300);
    }

    // ── POST pelo fetch ─────────────────────────────────────────────────────────
    function postar(dados) {
        var corpo = dados;
        if (!(dados instanceof FormData)) {
            corpo = new FormData();
            Object.keys(dados).forEach(function (chave) { corpo.append(chave, dados[chave]); });
        }
        if (!corpo.has('csrf_token')) corpo.append('csrf_token', cfg.csrf || '');

        return fetch('crm.php', {
            method: 'POST',
            body: corpo,
            credentials: 'same-origin',
            headers: { 'X-CRM-Ajax': '1', 'Accept': 'application/json' }
        }).then(function (resposta) {
            if (resposta.redirected) {
                window.location.reload(); // a sessão caiu: volta para o login
                throw new Error('sessao');
            }
            return resposta.json();
        }).catch(function (erro) {
            return {
                ok: false,
                mensagem: erro && erro.message === 'sessao' ? null : 'Não foi possível falar com o servidor. Confira a internet e tente de novo.'
            };
        });
    }

    // No celular a conversa cobre a tela inteira: o aviso da página (ex.: "Conversa transferida") vira um aviso flutuante.
    var avisoPagina = document.getElementById('crm-aviso-pagina');
    if (avisoPagina && layout && window.matchMedia('(max-width: 900px)').matches
        && (layout.classList.contains('crm-layout--com-conversa') || layout.classList.contains('crm-layout--nova'))) {
        setTimeout(function () { avisar(avisoPagina.textContent.trim(), avisoPagina.getAttribute('data-tipo')); }, 0);
    }

    // ── Ficha e rolagem ─────────────────────────────────────────────────────────
    document.querySelectorAll('[data-alternar-ficha]').forEach(function (botao) {
        botao.addEventListener('click', function () {
            if (layout) layout.classList.toggle('crm-ficha-aberta');
        });
    });

    function pertoDoFim() {
        return !mensagens || mensagens.scrollHeight - mensagens.scrollTop - mensagens.clientHeight < 90;
    }

    function rolarParaFim() {
        if (mensagens) mensagens.scrollTop = mensagens.scrollHeight;
    }

    rolarParaFim();
    window.addEventListener('load', rolarParaFim);

    // ── Texto com {variáveis} (respostas rápidas) ──────────────────────────────
    function preencherVariaveis(textoBase) {
        var contexto = cfg.contexto || {};
        var faltaram = [];
        var resultado = textoBase.replace(/\{([a-z_]+)\}/g, function (todo, nome) {
            var chave = nome === 'nome' ? 'primeiro_nome' : (nome === 'nome_completo' ? 'nome' : nome);
            if (!Object.prototype.hasOwnProperty.call(contexto, chave)) return todo;
            if (!contexto[chave]) {
                faltaram.push(todo);
                return '';
            }
            return contexto[chave];
        });
        resultado = resultado.replace(/,\s*([!?.,])/g, '$1').replace(/[ \t]{2,}/g, ' ').trim();
        if (faltaram.length) {
            avisar('Sem valor para ' + faltaram.join(', ') + ' (ex.: o contato não tem reserva marcada). Confira o texto.', 'erro');
        }
        return resultado;
    }

    // ── Compositor ──────────────────────────────────────────────────────────────
    function ajustarAltura() {
        if (!texto) return;
        texto.style.height = 'auto';
        texto.style.height = Math.min(texto.scrollHeight + 4, 200) + 'px';
    }

    function atualizarContador() {
        if (!texto || !contador) return;
        var limite = cfg.limite || 4096;
        var usado = texto.value.length;
        contador.hidden = usado < limite * 0.8;
        contador.textContent = usado.toLocaleString('pt-BR') + ' / ' + limite.toLocaleString('pt-BR');
        contador.classList.toggle('is-limite', usado >= limite);
    }

    var temporizadorRascunho = null;
    function salvarRascunho() {
        if (!chaveRascunho || !texto) return;
        guardar(chaveRascunho, texto.value.trim() !== '' ? texto.value : null);
    }

    function salvarRascunhoDepois() {
        clearTimeout(temporizadorRascunho);
        temporizadorRascunho = setTimeout(salvarRascunho, 400);
    }

    function inserirNoTexto(conteudo) {
        if (!texto) {
            avisar('Aqui não dá para escrever: o prazo de resposta passou.', 'erro');
            return;
        }
        var inicio = typeof texto.selectionStart === 'number' && document.activeElement === texto ? texto.selectionStart : texto.value.length;
        var fim = typeof texto.selectionEnd === 'number' && document.activeElement === texto ? texto.selectionEnd : texto.value.length;
        var antes = texto.value.slice(0, inicio);
        var depois = texto.value.slice(fim);
        var separador = antes && !/\s$/.test(antes) ? ' ' : '';
        texto.value = antes + separador + conteudo + depois;
        var posicao = (antes + separador + conteudo).length;
        if (layout) layout.classList.remove('crm-ficha-aberta');
        texto.focus();
        texto.setSelectionRange(posicao, posicao);
        atualizarContador();
        ajustarAltura();
        salvarRascunho();
    }

    document.addEventListener('click', function (evento) {
        var botao = evento.target.closest('[data-inserir]');
        if (botao) {
            evento.preventDefault();
            inserirNoTexto(botao.getAttribute('data-inserir'));
        }
    });

    // Respostas rápidas: "/" no começo da mensagem (ou o botão do raio). Setas escolhem, Enter/Tab usam.
    var respostas = cfg.respostas || [];
    var indiceResposta = -1;

    function opcoesResposta() {
        return caixaRespostas ? Array.prototype.slice.call(caixaRespostas.querySelectorAll('.crm-resposta-opcao')) : [];
    }

    function fecharRespostas() {
        if (caixaRespostas) caixaRespostas.hidden = true;
        indiceResposta = -1;
    }

    function marcarResposta() {
        opcoesResposta().forEach(function (opcao, indice) {
            var ativa = indice === indiceResposta;
            opcao.classList.toggle('is-ativa', ativa);
            opcao.setAttribute('aria-selected', ativa ? 'true' : 'false');
            if (ativa) opcao.scrollIntoView({ block: 'nearest' });
        });
    }

    function escolherResposta(resposta) {
        texto.value = preencherVariaveis(resposta.texto);
        fecharRespostas();
        texto.focus();
        atualizarContador();
        ajustarAltura();
        salvarRascunho();
    }

    function mostrarRespostas(forcar) {
        if (!caixaRespostas || !texto) return;
        var valor = texto.value;
        if (!forcar && (valor.charAt(0) !== '/' || /\s/.test(valor))) {
            fecharRespostas();
            return;
        }
        var termo = valor.charAt(0) === '/' ? valor.slice(1).toLowerCase() : '';
        var achadas = respostas.filter(function (resposta) {
            return resposta.atalho.toLowerCase().indexOf(termo) === 0
                || (termo.length > 1 && resposta.texto.toLowerCase().indexOf(termo) !== -1);
        });

        caixaRespostas.innerHTML = '';
        if (achadas.length === 0) {
            var vazio = document.createElement('p');
            vazio.className = 'crm-ajuda crm-respostas-vazio';
            vazio.textContent = respostas.length === 0
                ? 'Nenhuma resposta rápida cadastrada (Ajustes do CRM > Respostas rápidas).'
                : 'Nenhuma resposta com "' + termo + '".';
            caixaRespostas.appendChild(vazio);
        }
        achadas.forEach(function (resposta) {
            var botao = document.createElement('button');
            botao.type = 'button';
            botao.className = 'crm-resposta-opcao';
            botao.setAttribute('role', 'option');
            var atalho = document.createElement('strong');
            atalho.textContent = '/' + resposta.atalho;
            var corpo = document.createElement('span');
            corpo.textContent = resposta.texto;
            botao.appendChild(atalho);
            botao.appendChild(corpo);
            botao.addEventListener('mousedown', function (evento) { evento.preventDefault(); });
            botao.addEventListener('click', function () { escolherResposta(resposta); });
            caixaRespostas.appendChild(botao);
        });
        indiceResposta = achadas.length ? 0 : -1;
        caixaRespostas.hidden = false;
        marcarResposta();
    }

    var botaoRespostas = document.getElementById('crm-botao-respostas');
    if (botaoRespostas && texto) {
        botaoRespostas.addEventListener('click', function () {
            if (caixaRespostas && !caixaRespostas.hidden) {
                fecharRespostas();
                return;
            }
            if (texto.value.trim() === '') texto.value = '/';
            texto.focus();
            mostrarRespostas(true);
        });
    }

    var enviando = false;

    function criarBalaoPendente(conteudo) {
        if (!mensagens) return null;
        var balao = document.createElement('div');
        balao.className = 'crm-msg crm-msg--saida crm-msg--pendente';
        var corpo = document.createElement('div');
        corpo.className = 'crm-msg-texto';
        corpo.textContent = conteudo;
        var rodape = document.createElement('div');
        rodape.className = 'crm-msg-rodape';
        rodape.innerHTML = '<i class="fa-regular fa-clock" aria-hidden="true"></i> enviando';
        balao.appendChild(corpo);
        balao.appendChild(rodape);
        var vazio = mensagens.querySelector('.crm-vazio');
        if (vazio) vazio.remove();
        mensagens.appendChild(balao);
        rolarParaFim();
        return balao;
    }

    function enviarTexto() {
        // Com um arquivo escolhido, o texto vira a legenda e quem envia é o crm-midia.js.
        if (window.CrmMidia && window.CrmMidia.temAnexo()) {
            window.CrmMidia.enviar();
            return;
        }
        if (!formEnvio || !texto || enviando) return;
        var conteudo = texto.value.trim();
        if (conteudo === '') return;
        enviando = true;

        var dados = new FormData(formEnvio);
        dados.set('texto', conteudo);
        var balao = criarBalaoPendente(conteudo);
        texto.value = '';
        fecharRespostas();
        atualizarContador();
        ajustarAltura();
        salvarRascunho();

        postar(dados).then(function (resposta) {
            enviando = false;
            if (resposta.ok) limparCitacao();
            if (!resposta.ok) {
                if (balao) balao.remove();
                if (texto.value === '') {
                    texto.value = conteudo;
                    salvarRascunho();
                    atualizarContador();
                    ajustarAltura();
                }
                if (resposta.mensagem) avisar(resposta.mensagem, 'erro');
            }
            atualizar(true);
        });
    }

    if (texto) {
        texto.addEventListener('keydown', function (evento) {
            var aberta = caixaRespostas && !caixaRespostas.hidden;
            if (aberta && (evento.key === 'ArrowDown' || evento.key === 'ArrowUp')) {
                var total = opcoesResposta().length;
                if (total) {
                    evento.preventDefault();
                    indiceResposta = (indiceResposta + (evento.key === 'ArrowDown' ? 1 : -1) + total) % total;
                    marcarResposta();
                }
                return;
            }
            if (aberta && (evento.key === 'Enter' || evento.key === 'Tab') && indiceResposta >= 0) {
                evento.preventDefault();
                var opcao = opcoesResposta()[indiceResposta];
                if (opcao) opcao.click();
                return;
            }
            if (evento.key === 'Escape' && aberta) {
                evento.preventDefault();
                evento.stopPropagation();
                fecharRespostas();
                return;
            }
            if (evento.key === 'Enter' && !evento.shiftKey && !evento.isComposing) {
                evento.preventDefault();
                enviarTexto();
            }
        });
        texto.addEventListener('input', function () {
            mostrarRespostas(false);
            atualizarContador();
            ajustarAltura();
            salvarRascunhoDepois();
        });
        texto.addEventListener('blur', function () { setTimeout(fecharRespostas, 150); });

        // Rascunho guardado neste navegador (some ao enviar).
        if (chaveRascunho && texto.value === '') {
            var rascunho = lerGuardado(chaveRascunho);
            if (rascunho) texto.value = rascunho;
        }
        atualizarContador();
        ajustarAltura();
        if (window.matchMedia('(min-width: 901px)').matches) texto.focus();
    }

    if (formEnvio) {
        formEnvio.addEventListener('submit', function (evento) {
            evento.preventDefault();
            enviarTexto();
        });
    }

    // ── Nota interna ────────────────────────────────────────────────────────────
    var formNota = document.getElementById('crm-form-nota');
    if (formNota) {
        formNota.addEventListener('submit', function (evento) {
            evento.preventDefault();
            var area = formNota.querySelector('textarea');
            var botao = formNota.querySelector('button[type="submit"]');
            if (!area.value.trim()) return;
            botao.disabled = true;
            postar(new FormData(formNota)).then(function (resposta) {
                botao.disabled = false;
                if (resposta.ok) {
                    area.value = '';
                    avisar(resposta.mensagem || 'Nota adicionada.');
                    if (layout) layout.classList.remove('crm-ficha-aberta');
                    atualizar(true);
                } else if (resposta.mensagem) {
                    avisar(resposta.mensagem, 'erro');
                }
            });
        });
    }

    // ── Modelos: um campo por variável, já preenchido pelo mapa do modelo ───────
    function dinheiro(valor) {
        return 'R$ ' + valor.toFixed(2).replace('.', ',');
    }

    function capitalizar(palavra) {
        if (!palavra) return '';
        if (palavra === palavra.toUpperCase() || palavra === palavra.toLowerCase()) {
            return palavra.charAt(0).toUpperCase() + palavra.slice(1).toLowerCase();
        }
        return palavra;
    }

    document.querySelectorAll('.crm-template-select').forEach(function (select) {
        var prefixo = select.getAttribute('data-prefixo');
        var areaVariaveis = document.getElementById(prefixo + '-variaveis');
        var previa = document.getElementById(prefixo + '-previa');
        var custo = document.getElementById(prefixo + '-custo');

        function contextoDoFormulario() {
            if (prefixo !== 'nova') return cfg.contexto || {};
            var campoNome = document.getElementById('crm-nova-nome');
            var nome = campoNome ? campoNome.value.trim() : '';
            var base = cfg.contexto || {};
            return {
                primeiro_nome: capitalizar(nome.split(/\s+/)[0] || ''),
                nome: nome,
                saudacao: base.saudacao || '',
                churrascaria: base.churrascaria || '',
                atendente: base.atendente || ''
            };
        }

        function atualizarPrevia() {
            var opcao = select.options[select.selectedIndex];
            var corpo = opcao ? (opcao.getAttribute('data-corpo') || '') : '';
            var campos = areaVariaveis.querySelectorAll('input');
            previa.textContent = corpo.replace(/\{\{\s*(\d+)\s*\}\}/g, function (todo, numero) {
                var campo = campos[parseInt(numero, 10) - 1];
                return campo && campo.value !== '' ? campo.value : todo;
            });
            previa.hidden = corpo === '';
        }

        function atualizarCusto() {
            if (!custo) return;
            var opcao = select.options[select.selectedIndex];
            var categoria = opcao ? opcao.getAttribute('data-categoria') : '';
            if (!categoria) {
                custo.hidden = true;
                return;
            }
            var janelaAberta = (cfg.janela || '').indexOf('aberta') === 0;
            var preco = (cfg.precos || {})[categoria] || 0;
            custo.hidden = false;
            custo.textContent = categoria === 'UTILITY' && janelaAberta
                ? 'Grátis: modelo de utilidade dentro do prazo de 24 h.'
                : 'Cobrado pela Meta: cerca de ' + dinheiro(preco) + ' por mensagem.';
        }

        function montarCampos() {
            var opcao = select.options[select.selectedIndex];
            var quantidade = opcao ? parseInt(opcao.getAttribute('data-variaveis') || '0', 10) : 0;
            var mapa = [];
            try { mapa = JSON.parse(opcao.getAttribute('data-mapa') || '[]'); } catch (e) { mapa = []; }
            var contexto = contextoDoFormulario();
            areaVariaveis.innerHTML = '';
            for (var i = 1; i <= quantidade; i++) {
                var item = mapa[i - 1] || {};
                var rotulo = document.createElement('label');
                rotulo.className = 'crm-campo';
                var legenda = document.createElement('span');
                legenda.textContent = 'Variável {{' + i + '}}' + (item.fonte ? ' · ' + (ROTULOS_FONTE[item.fonte] || item.fonte) : '');
                var campo = document.createElement('input');
                campo.type = 'text';
                campo.name = 'variaveis[]';
                campo.required = true;
                campo.maxLength = 300;
                campo.value = item.fonte === 'fixo' ? (item.texto || '') : (item.fonte ? (contexto[item.fonte] || '') : '');
                campo.addEventListener('input', atualizarPrevia);
                rotulo.appendChild(legenda);
                rotulo.appendChild(campo);
                areaVariaveis.appendChild(rotulo);
            }
            atualizarPrevia();
            atualizarCusto();
        }

        select.addEventListener('change', montarCampos);
        if (select.value) montarCampos();
    });

    // "Retomar com o modelo": abre o envio de modelo já com ele escolhido.
    document.addEventListener('click', function (evento) {
        var botao = evento.target.closest('[data-usar-modelo]');
        if (!botao) return;
        var detalhe = document.getElementById('crm-detalhe-template');
        var select = detalhe ? detalhe.querySelector('.crm-template-select') : null;
        if (!select) return;
        detalhe.open = true;
        select.value = botao.getAttribute('data-usar-modelo');
        select.dispatchEvent(new Event('change'));
        detalhe.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        select.focus();
    });

    var formTemplate = document.getElementById('crm-form-template');
    if (formTemplate) {
        formTemplate.addEventListener('submit', function (evento) {
            evento.preventDefault();
            var botao = formTemplate.querySelector('button[type="submit"]');
            botao.disabled = true;
            postar(new FormData(formTemplate)).then(function (resposta) {
                botao.disabled = false;
                avisar(resposta.mensagem || (resposta.ok ? 'Modelo enviado.' : 'Não deu para enviar o modelo.'), resposta.ok ? 'ok' : 'erro');
                if (resposta.ok) atualizar(true);
            });
        });
    }

    // ── Etiquetas: liga e desliga com um clique ─────────────────────────────────
    var formEtiquetas = document.getElementById('crm-form-etiquetas');
    if (formEtiquetas) {
        formEtiquetas.addEventListener('change', function (evento) {
            var caixa = evento.target;
            if (!caixa.matches('input[data-etiqueta]')) return;
            var rotulo = caixa.closest('.crm-etiqueta-opcao');
            caixa.disabled = true;
            postar({ acao: 'etiqueta_alternar', conversa_id: cfg.conversaId, etiqueta_id: caixa.getAttribute('data-etiqueta') }).then(function (resposta) {
                caixa.disabled = false;
                if (resposta.ok) {
                    caixa.checked = !!resposta.marcada;
                    if (rotulo) rotulo.classList.toggle('is-marcada', !!resposta.marcada);
                    atualizar(true);
                } else {
                    caixa.checked = !caixa.checked;
                    avisar(resposta.mensagem || 'Não deu para salvar a etiqueta.', 'erro');
                }
            });
        });
    }

    // ── Busca de clientes (ligar a conversa e nova conversa) ────────────────────
    function buscaClientes(campo, resultado, aoEscolher, tipoBotao) {
        if (!campo || !resultado) return;
        var temporizador = null;
        var pedido = 0;
        campo.addEventListener('input', function () {
            clearTimeout(temporizador);
            temporizador = setTimeout(function () {
                var termo = campo.value.trim();
                if (termo.length < 2) {
                    resultado.innerHTML = '';
                    return;
                }
                var esteP = ++pedido;
                fetch('crm.php?acao=buscar_clientes&q=' + encodeURIComponent(termo), { credentials: 'same-origin' })
                    .then(function (resposta) { return resposta.json(); })
                    .then(function (clientes) {
                        if (esteP !== pedido) return;
                        resultado.innerHTML = '';
                        if (!clientes.length) {
                            var vazio = document.createElement('li');
                            vazio.className = 'crm-ajuda';
                            vazio.textContent = 'Nenhum cliente encontrado.';
                            resultado.appendChild(vazio);
                            return;
                        }
                        clientes.forEach(function (cliente) {
                            var item = document.createElement('li');
                            var botao = document.createElement('button');
                            botao.type = tipoBotao;
                            botao.className = 'crm-resposta-opcao';
                            botao.textContent = cliente.nome + ' · ' + cliente.telefone + (cliente.churrascaria ? ' · ' + cliente.churrascaria : '');
                            botao.addEventListener('click', function (evento) { aoEscolher(cliente, evento); });
                            item.appendChild(botao);
                            resultado.appendChild(item);
                        });
                    })
                    .catch(function () { /* sem rede: tenta na próxima tecla */ });
            }, 300);
        });
    }

    buscaClientes(document.getElementById('crm-busca-cliente'), document.getElementById('crm-resultado-clientes'), function (cliente) {
        document.getElementById('crm-cliente-id').value = cliente.id;
    }, 'submit');

    buscaClientes(document.getElementById('crm-nova-busca'), document.getElementById('crm-nova-resultado'), function (cliente) {
        document.getElementById('crm-nova-telefone').value = cliente.telefone;
        document.getElementById('crm-nova-nome').value = cliente.nome;
        document.getElementById('crm-nova-busca').value = cliente.nome;
        document.getElementById('crm-nova-resultado').innerHTML = '';
        var select = document.querySelector('.crm-template-select[data-prefixo="nova"]');
        if (select && select.value) select.dispatchEvent(new Event('change'));
    }, 'button');

    // ── Modo de teste: simula o cliente tocando num botão do modelo ─────────────
    document.addEventListener('click', function (evento) {
        var botao = evento.target.closest('[data-simular-botao]');
        if (!botao) return;
        botao.disabled = true;
        postar({
            acao: 'simular_botao',
            conversa_id: cfg.conversaId,
            mensagem_id: botao.getAttribute('data-simular-botao'),
            indice: botao.getAttribute('data-indice')
        }).then(function (resposta) {
            if (resposta.ok) {
                avisar(resposta.mensagem);
                setTimeout(function () { window.location.reload(); }, 500);
            } else {
                botao.disabled = false;
                avisar(resposta.mensagem || 'Não deu para simular o toque.', 'erro');
            }
        });
    });

    // ── Avisos de mensagem nova (som e notificação do navegador) ────────────────
    var botaoAvisos = document.getElementById('crm-avisos');
    var somContexto = null;

    function avisosLigados() {
        return lerGuardado('crm:avisos') === '1';
    }

    function mostrarEstadoAvisos() {
        if (!botaoAvisos) return;
        var ligado = avisosLigados();
        botaoAvisos.setAttribute('aria-pressed', ligado ? 'true' : 'false');
        botaoAvisos.classList.toggle('is-ligado', ligado);
        var icone = botaoAvisos.querySelector('i');
        if (icone) icone.className = ligado ? 'fa-solid fa-bell' : 'fa-regular fa-bell-slash';
        botaoAvisos.title = ligado ? 'Avisos ligados (clique para desligar)' : 'Avisar com som e notificação quando chegar mensagem nova';
    }

    function prepararSom() {
        try {
            somContexto = somContexto || new (window.AudioContext || window.webkitAudioContext)();
            if (somContexto.state === 'suspended') somContexto.resume();
        } catch (e) {
            somContexto = null;
        }
    }

    function tocarSom() {
        prepararSom();
        if (!somContexto) return;
        var inicio = somContexto.currentTime;
        [880, 1320].forEach(function (frequencia, indice) {
            var oscilador = somContexto.createOscillator();
            var volume = somContexto.createGain();
            var t = inicio + indice * 0.16;
            oscilador.type = 'sine';
            oscilador.frequency.value = frequencia;
            volume.gain.setValueAtTime(0.0001, t);
            volume.gain.exponentialRampToValueAtTime(0.16, t + 0.02);
            volume.gain.exponentialRampToValueAtTime(0.0001, t + 0.14);
            oscilador.connect(volume);
            volume.connect(somContexto.destination);
            oscilador.start(t);
            oscilador.stop(t + 0.15);
        });
    }

    if (botaoAvisos) {
        mostrarEstadoAvisos();
        botaoAvisos.addEventListener('click', function () {
            if (avisosLigados()) {
                guardar('crm:avisos', '0');
                mostrarEstadoAvisos();
                desligarPush();
                avisar('Avisos desligados neste aparelho.');
                return;
            }
            guardar('crm:avisos', '1');
            mostrarEstadoAvisos();
            tocarSom();
            var pedido = 'Notification' in window && Notification.permission === 'default'
                ? Notification.requestPermission()
                : Promise.resolve('Notification' in window ? Notification.permission : 'denied');
            pedido.then(function (permissao) {
                if (permissao !== 'granted') {
                    avisar('Avisos ligados só com som e com o CRM aberto: o navegador não liberou as notificações.', 'info');
                    return;
                }
                if (!PUSH_SUPORTADO) {
                    avisar(IOS_SEM_APP
                        ? 'Avisos ligados com o CRM aberto. No iPhone, para avisar com o CRM fechado, adicione o sistema à Tela de Início (Compartilhar > Adicionar à Tela de Início) e ligue o sino por lá.'
                        : 'Avisos ligados com o CRM aberto. Este navegador não recebe aviso com o CRM fechado.', 'info');
                    return;
                }
                ligarPush(false).then(function (ok) {
                    if (ok) avisar('Avisos ligados: som e notificação, também com o CRM fechado neste aparelho.');
                });
            });
        });
    }

    // ── Aviso com o CRM fechado (Web Push pelo service-worker.js; servidor: crm-push.php) ──
    var PUSH_SUPORTADO = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    var IOS_SEM_APP = /iPhone|iPad|iPod/.test(navigator.userAgent) && !window.navigator.standalone;

    function bytesDaChave(base64url) {
        var base64 = (base64url + '==='.slice((base64url.length + 3) % 4)).replace(/-/g, '+').replace(/_/g, '/');
        var bruto = window.atob(base64);
        var bytes = new Uint8Array(bruto.length);
        for (var i = 0; i < bruto.length; i++) bytes[i] = bruto.charCodeAt(i);
        return bytes;
    }

    function mesmaChave(buffer, bytes) {
        if (!buffer) return false;
        var atual = new Uint8Array(buffer);
        if (atual.length !== bytes.length) return false;
        for (var i = 0; i < atual.length; i++) if (atual[i] !== bytes[i]) return false;
        return true;
    }

    function postarPush(dados) {
        var corpo = new FormData();
        Object.keys(dados).forEach(function (chave) { corpo.append(chave, dados[chave]); });
        corpo.append('csrf_token', cfg.csrf || '');
        return fetch('crm-push.php', { method: 'POST', body: corpo, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (resposta) { return resposta.json(); });
    }

    function registroSw() {
        return navigator.serviceWorker.getRegistration().then(function (registro) {
            return registro || navigator.serviceWorker.register('service-worker.js');
        }).then(function () { return navigator.serviceWorker.ready; });
    }

    function ligarPush(silencioso) {
        if (!PUSH_SUPORTADO || Notification.permission !== 'granted') return Promise.resolve(false);
        var registro;
        return registroSw().then(function (r) {
            registro = r;
            return fetch('crm-push.php?acao=chave', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
        }).then(function (resposta) { return resposta.json(); }).then(function (resposta) {
            if (!resposta.ok) throw new Error(resposta.mensagem || 'o servidor não tem a chave de aviso');
            var chave = bytesDaChave(resposta.chave);
            return registro.pushManager.getSubscription().then(function (atual) {
                // A chave do site mudou (servidor novo): refaz a inscrição.
                if (atual && atual.options && !mesmaChave(atual.options.applicationServerKey, chave)) {
                    return atual.unsubscribe().then(function () { return null; });
                }
                return atual;
            }).then(function (atual) {
                return atual || registro.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: chave });
            });
        }).then(function (inscricao) {
            var json = inscricao.toJSON();
            return postarPush({ acao: 'inscrever', endpoint: json.endpoint, p256dh: json.keys.p256dh, auth: json.keys.auth });
        }).then(function (resposta) {
            if (!resposta.ok) throw new Error(resposta.mensagem || 'o servidor recusou');
            guardar('crm:push', '1');
            return true;
        }).catch(function (erro) {
            guardar('crm:push', null);
            if (!silencioso) avisar('O aviso com o CRM fechado não ligou (' + (erro && erro.message ? erro.message : 'erro do navegador') + '). Os avisos continuam com o CRM aberto.', 'erro');
            return false;
        });
    }

    function desligarPush() {
        guardar('crm:push', null);
        if (!PUSH_SUPORTADO) return;
        navigator.serviceWorker.getRegistration().then(function (registro) {
            return registro ? registro.pushManager.getSubscription() : null;
        }).then(function (inscricao) {
            if (!inscricao) return;
            postarPush({ acao: 'cancelar', endpoint: inscricao.endpoint }).catch(function () {});
            return inscricao.unsubscribe();
        }).catch(function () { /* sem service worker: nada a desfazer */ });
    }

    // Sino já ligado: confere a inscrição (o navegador pode ter trocado o endereço, ou outra pessoa entrou).
    if (botaoAvisos && avisosLigados() && PUSH_SUPORTADO && Notification.permission === 'granted') {
        ligarPush(true);
    }

    // O navegador só libera som depois de um clique na página.
    document.addEventListener('pointerdown', function () {
        if (avisosLigados()) prepararSom();
    }, { once: true });

    function avisarEntrada(entrada) {
        var visivel = document.visibilityState === 'visible';
        if (cfg.conversaId && entrada.conversa === cfg.conversaId && visivel) return; // já está na tela
        if (visivel) avisar('Nova mensagem de ' + (entrada.nome || 'contato') + (entrada.previa ? ': ' + entrada.previa : ''), 'info');
        if (!avisosLigados()) return;
        tocarSom();
        // Com o aviso com o CRM fechado ligado, o service worker já mostra a notificação (não duplica).
        if (!visivel && lerGuardado('crm:push') !== '1' && 'Notification' in window && Notification.permission === 'granted') {
            var notificacao = new Notification(entrada.nome || 'Nova mensagem no CRM', {
                body: entrada.previa || '',
                tag: 'crm-' + entrada.conversa,
                icon: 'icons/icon-192.png'
            });
            notificacao.onclick = function () {
                window.focus();
                window.location.href = 'crm.php?c=' + entrada.conversa;
                notificacao.close();
            };
        }
    }

    // ── Atualização automática ──────────────────────────────────────────────────
    var ultimaEntradaId = cfg.ultimaEntradaId || 0;
    var atualizando = false;

    function trocarContador(seletor, valor) {
        document.querySelectorAll(seletor).forEach(function (elemento) {
            elemento.textContent = valor;
            if (elemento.hasAttribute('data-contador-aba') || elemento.hasAttribute('data-contador-aguardando')) {
                elemento.hidden = !valor;
            }
        });
    }

    function aplicar(dados) {
        if (lista && lista.getAttribute('data-assinatura') !== dados.assinaturaLista) {
            lista.setAttribute('data-assinatura', dados.assinaturaLista);
            var rolagemLista = lista.scrollTop;
            lista.innerHTML = dados.lista;
            lista.scrollTop = rolagemLista;
        }
        // Áudio ou vídeo tocando: não troca o histórico agora (cortaria o som); tenta na próxima atualização.
        var tocando = window.CrmMidia && window.CrmMidia.tocando();
        if (mensagens && !tocando && dados.mensagens !== '' && mensagens.getAttribute('data-assinatura') !== dados.assinaturaMensagens) {
            mensagens.setAttribute('data-assinatura', dados.assinaturaMensagens);
            var estavaNoFim = pertoDoFim();
            mensagens.innerHTML = dados.mensagens;
            if (window.CrmMidia) window.CrmMidia.depoisDeAtualizar();
            if (estavaNoFim) rolarParaFim();
        }

        trocarContador('[data-contador-aba="aguardando"]', dados.aguardando);
        trocarContador('[data-contador-aba="nao_lidas"]', dados.conversasNaoLidas);
        trocarContador('[data-contador-aba="abertas"]', dados.abertas);
        trocarContador('[data-contador-aba="minhas"]', dados.minhas);
        trocarContador('[data-contador-aguardando]', dados.aguardando);
        trocarContador('[data-contador-painel="aguardando"]', dados.aguardando);
        trocarContador('[data-contador-painel="naoLidas"]', dados.naoLidas);
        document.title = (dados.naoLidas > 0 ? '(' + dados.naoLidas + ') ' : '') + 'CRM - Churrascaria Pampulha';

        if (dados.ultimaEntrada && dados.ultimaEntrada.id > ultimaEntradaId) {
            if (ultimaEntradaId > 0) avisarEntrada(dados.ultimaEntrada);
            ultimaEntradaId = dados.ultimaEntrada.id;
        }

        // O prazo abriu ou fechou: recarrega para trocar o compositor, se nada foi digitado.
        if (mensagens && dados.janela !== cfg.janela && (!texto || texto.value.trim() === '')) {
            window.location.reload();
        }
    }

    function atualizar(imediato) {
        if (atualizando && !imediato) return;
        atualizando = true;
        var url = new URL(window.location.href);
        url.hash = '';
        url.searchParams.set('parcial', '1');
        url.searchParams.set('visivel', document.visibilityState === 'visible' ? '1' : '0');
        fetch(url.toString(), { credentials: 'same-origin', headers: { 'X-Dashboard-Auto-Refresh': '1' } })
            .then(function (resposta) {
                if (resposta.redirected || !resposta.ok) throw new Error('sessao');
                return resposta.json();
            })
            .then(aplicar)
            .catch(function () { /* sem rede ou sessão encerrada: o controle de sessão cuida */ })
            .then(function () { atualizando = false; });
    }

    function agendar() {
        setTimeout(function () {
            atualizar(false);
            agendar();
        }, document.visibilityState === 'visible' ? 5000 : 15000);
    }
    agendar();
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') atualizar(true);
    });

    // ── Prazo de resposta em contagem regressiva ────────────────────────────────
    var janelaElemento = document.querySelector('.crm-janela--aberta[data-janela-ate]');
    function atualizarJanela() {
        if (!janelaElemento) return;
        var fim = Date.parse(janelaElemento.getAttribute('data-janela-ate'));
        if (isNaN(fim)) return;
        var resta = fim - (Date.now() + deslocamentoRelogio);
        if (resta <= 0) {
            if (!texto || texto.value.trim() === '') window.location.reload();
            return;
        }
        var horas = Math.floor(resta / 3600000);
        var minutos = Math.floor((resta % 3600000) / 60000);
        var span = janelaElemento.querySelector('span');
        if (span) {
            span.textContent = 'Resposta livre por mais ' + (horas > 0 ? horas + ' h ' + (minutos < 10 ? '0' : '') + minutos + ' min' : minutos + ' min');
        }
        janelaElemento.classList.toggle('crm-janela--acabando', resta < 2 * 3600000);
    }
    atualizarJanela();
    setInterval(atualizarJanela, 30000);

    // ── Atalhos de teclado ──────────────────────────────────────────────────────
    var busca = document.getElementById('crm-busca');
    var painelAtalhos = document.getElementById('crm-atalhos');
    var botaoAtalhos = document.getElementById('crm-atalhos-botao');

    function alternarAtalhos(abrir) {
        if (!painelAtalhos || !botaoAtalhos) return;
        var aberto = typeof abrir === 'boolean' ? abrir : painelAtalhos.hidden;
        painelAtalhos.hidden = !aberto;
        botaoAtalhos.setAttribute('aria-expanded', aberto ? 'true' : 'false');
    }

    if (botaoAtalhos) botaoAtalhos.addEventListener('click', function () { alternarAtalhos(); });

    // O painel flutua sobre a conversa: um clique fora dele fecha.
    document.addEventListener('click', function (evento) {
        if (!painelAtalhos || painelAtalhos.hidden) return;
        if (painelAtalhos.contains(evento.target) || (botaoAtalhos && botaoAtalhos.contains(evento.target))) return;
        alternarAtalhos(false);
    });

    function irPara(direcao) {
        var itens = Array.prototype.slice.call(document.querySelectorAll('#crm-lista .crm-item'));
        if (!itens.length) return;
        var atual = -1;
        itens.forEach(function (item, indice) { if (item.classList.contains('is-atual')) atual = indice; });
        var proximo = atual === -1 ? (direcao > 0 ? 0 : itens.length - 1) : Math.min(itens.length - 1, Math.max(0, atual + direcao));
        if (proximo !== atual) window.location.href = itens[proximo].href;
    }

    document.addEventListener('keydown', function (evento) {
        var alvo = evento.target;
        var digitando = alvo && (alvo.tagName === 'INPUT' || alvo.tagName === 'TEXTAREA' || alvo.tagName === 'SELECT' || alvo.isContentEditable);

        if ((evento.ctrlKey || evento.metaKey) && evento.code === 'KeyK') {
            if (busca) {
                evento.preventDefault();
                // No celular a lista fica escondida com a conversa aberta: mostra a lista para buscar.
                if (layout && window.matchMedia('(max-width: 900px)').matches) layout.classList.remove('crm-layout--com-conversa');
                busca.focus();
                busca.select();
            }
            return;
        }
        if (evento.altKey && (evento.key === 'ArrowDown' || evento.key === 'ArrowUp')) {
            evento.preventDefault();
            irPara(evento.key === 'ArrowDown' ? 1 : -1);
            return;
        }
        if (evento.altKey && evento.code === 'KeyA') {
            evento.preventDefault();
            window.location.href = 'crm.php?aba=aguardando&abrir_primeira=1';
            return;
        }
        if (evento.altKey && evento.code === 'KeyI') {
            var inicio = document.querySelector('.crm-botao-inicio');
            if (inicio) {
                evento.preventDefault();
                window.location.href = inicio.href;
            }
            return;
        }
        if (evento.key === 'Escape') {
            alternarAtalhos(false);
            if (!digitando && layout) layout.classList.remove('crm-ficha-aberta');
            return;
        }
        if (!digitando && evento.key === '?') {
            evento.preventDefault();
            alternarAtalhos();
        }
    });
    // ── Largura das colunas (lista | conversa | ficha) ajustável ────────────────
    // Divisores arrastáveis entre as colunas; setas do teclado também mudam (Shift = passo maior) e
    // duplo clique ou Delete voltam ao padrão. As larguras ficam guardadas neste navegador.
    (function () {
        if (!layout || !window.getComputedStyle) return;
        var MIN = { lista: 240, ficha: 240 }, MAX = { lista: 640, ficha: 720 }, CONVERSA_MIN = 360;
        var CHAVE = { lista: 'crm:largura:lista', ficha: 'crm:largura:ficha' };
        var celular = window.matchMedia('(max-width: 900px)');
        var divisores = {};

        function coluna(lado) { return layout.querySelector(lado === 'lista' ? '.crm-coluna-lista' : '.crm-coluna-ficha'); }
        function visivel(el) { return !!(el && el.offsetWidth > 0); }
        function vao() { return parseFloat(getComputedStyle(layout).columnGap) || 12; }

        function limiteMaximo(lado) {
            var outro = coluna(lado === 'lista' ? 'ficha' : 'lista');
            var colunas = visivel(outro) ? 3 : 2;
            var livre = layout.clientWidth - (colunas - 1) * vao() - (visivel(outro) ? outro.offsetWidth : 0) - CONVERSA_MIN;
            return Math.max(MIN[lado], Math.min(MAX[lado], livre));
        }

        function aplicar(lado, largura, salvar) {
            if (largura === null) {
                layout.style.removeProperty('--crm-largura-' + lado);
                if (salvar) guardar(CHAVE[lado], null);
            } else {
                largura = Math.round(Math.max(MIN[lado], Math.min(limiteMaximo(lado), largura)));
                layout.style.setProperty('--crm-largura-' + lado, largura + 'px');
                if (salvar) guardar(CHAVE[lado], String(largura));
            }
            posicionar();
        }

        function posicionar() {
            ['lista', 'ficha'].forEach(function (lado) {
                var d = divisores[lado], col = coluna(lado);
                if (!d) return;
                if (celular.matches || !visivel(col) || !visivel(layout.querySelector('.crm-coluna-conversa'))) { d.hidden = true; return; }
                d.hidden = false;
                var x = lado === 'lista' ? col.offsetLeft + col.offsetWidth + vao() / 2 : col.offsetLeft - vao() / 2;
                d.style.left = x + 'px';
                d.setAttribute('aria-valuenow', String(col.offsetWidth));
                d.setAttribute('aria-valuemax', String(limiteMaximo(lado)));
            });
        }

        function criar(lado) {
            if (!coluna(lado)) return;
            var d = document.createElement('div');
            d.className = 'crm-divisor crm-divisor--' + lado;
            d.setAttribute('role', 'separator');
            d.setAttribute('aria-orientation', 'vertical');
            d.setAttribute('aria-valuemin', String(MIN[lado]));
            d.setAttribute('aria-label', lado === 'lista' ? 'Largura da lista de conversas' : 'Largura da ficha do cliente');
            d.tabIndex = 0;
            d.title = 'Arraste para aumentar ou diminuir · duplo clique volta ao tamanho padrão';
            layout.appendChild(d);
            divisores[lado] = d;

            var inicioX = 0, inicioLargura = 0;
            function mover(evento) {
                var dx = evento.clientX - inicioX;
                aplicar(lado, inicioLargura + (lado === 'lista' ? dx : -dx), false);
            }
            function soltar(evento) {
                d.classList.remove('is-arrastando');
                document.documentElement.classList.remove('crm-redimensionando');
                d.removeEventListener('pointermove', mover);
                d.removeEventListener('pointerup', soltar);
                d.removeEventListener('pointercancel', soltar);
                try { d.releasePointerCapture(evento.pointerId); } catch (e) { /* já solto */ }
                guardar(CHAVE[lado], String(coluna(lado).offsetWidth));
            }
            d.addEventListener('pointerdown', function (evento) {
                if (evento.button !== 0) return;
                evento.preventDefault();
                inicioX = evento.clientX;
                inicioLargura = coluna(lado).offsetWidth;
                d.classList.add('is-arrastando');
                document.documentElement.classList.add('crm-redimensionando');
                try { d.setPointerCapture(evento.pointerId); } catch (e) { /* navegador antigo */ }
                d.addEventListener('pointermove', mover);
                d.addEventListener('pointerup', soltar);
                d.addEventListener('pointercancel', soltar);
            });
            d.addEventListener('dblclick', function () { aplicar(lado, null, true); });
            d.addEventListener('keydown', function (evento) {
                var passo = evento.shiftKey ? 60 : 20;
                var sinal = lado === 'lista' ? 1 : -1;
                if (evento.key === 'ArrowRight' || evento.key === 'ArrowLeft') {
                    evento.preventDefault();
                    var delta = (evento.key === 'ArrowRight' ? passo : -passo) * sinal;
                    aplicar(lado, coluna(lado).offsetWidth + delta, true);
                } else if (evento.key === 'Delete' || evento.key === 'Backspace') {
                    evento.preventDefault();
                    aplicar(lado, null, true);
                }
            });
        }

        criar('lista');
        criar('ficha');
        ['lista', 'ficha'].forEach(function (lado) {
            var salvo = parseInt(lerGuardado(CHAVE[lado]) || '', 10);
            if (salvo > 0 && coluna(lado)) layout.style.setProperty('--crm-largura-' + lado, Math.max(MIN[lado], Math.min(MAX[lado], salvo)) + 'px');
        });
        encaixar();

        // Largura guardada num monitor grande pode não caber numa tela menor: encolhe as colunas
        // ajustadas (sem salvar) até a conversa ter pelo menos CONVERSA_MIN.
        function encaixar() {
            if (!celular.matches) {
                ['ficha', 'lista'].forEach(function (lado) {
                    if (layout.style.getPropertyValue('--crm-largura-' + lado) && visivel(coluna(lado))) {
                        var largura = coluna(lado).offsetWidth;
                        if (largura > limiteMaximo(lado)) aplicar(lado, largura, false);
                    }
                });
            }
            posicionar();
        }

        // Reposiciona quando a janela muda, a ficha abre/fecha (classe do layout) ou o celular vira desktop.
        var aguardando = false;
        function agendar() {
            if (aguardando) return;
            aguardando = true;
            window.requestAnimationFrame(function () { aguardando = false; encaixar(); });
        }
        window.addEventListener('resize', agendar);
        if (window.ResizeObserver) new ResizeObserver(agendar).observe(layout);
        if (window.MutationObserver) new MutationObserver(agendar).observe(layout, { attributes: true, attributeFilter: ['class'] });
    })();

    // ── Responder citando uma mensagem ──────────────────────────────────────────
    var citando = document.getElementById('crm-citando');
    var campoCitacao = document.getElementById('crm-resposta-a');

    function citar(botao) {
        if (!citando || !campoCitacao || !texto) {
            avisar('O prazo de resposta desta conversa acabou: não dá para responder agora.', 'erro');
            return;
        }
        campoCitacao.value = botao.getAttribute('data-responder');
        document.getElementById('crm-citando-quem').textContent = botao.getAttribute('data-quem') || '';
        document.getElementById('crm-citando-previa').textContent = botao.getAttribute('data-previa') || '';
        citando.hidden = false;
        texto.focus();
    }

    function limparCitacao() {
        if (campoCitacao) campoCitacao.value = '';
        if (citando) citando.hidden = true;
    }

    function destacarMensagem(id) {
        var alvo = mensagens && mensagens.querySelector('[data-mensagem="' + String(parseInt(id, 10)) + '"]');
        if (!alvo) {
            avisar('A mensagem citada é antiga e não está carregada nesta tela.', 'info');
            return;
        }
        alvo.scrollIntoView({ block: 'center', behavior: 'smooth' });
        alvo.classList.remove('crm-msg--destaque');
        void alvo.offsetWidth; // reinicia a animação
        alvo.classList.add('crm-msg--destaque');
        setTimeout(function () { alvo.classList.remove('crm-msg--destaque'); }, 1800);
    }

    document.addEventListener('click', function (evento) {
        var responder = evento.target.closest('[data-responder]');
        if (responder) {
            citar(responder);
            return;
        }
        var ir = evento.target.closest('[data-ir-mensagem]');
        if (ir) destacarMensagem(ir.getAttribute('data-ir-mensagem'));
    });
    var cancelarCitacao = document.getElementById('crm-citando-cancelar');
    if (cancelarCitacao) cancelarCitacao.addEventListener('click', function () { limparCitacao(); if (texto) texto.focus(); });
    if (texto) {
        texto.addEventListener('keydown', function (evento) {
            if (evento.key === 'Escape' && !evento.defaultPrevented && citando && !citando.hidden) {
                evento.preventDefault();
                limparCitacao();
            }
        });
    }

    // No celular: arrastar o balão para a direita responde citando (como no WhatsApp).
    if (mensagens && window.matchMedia('(hover: none)').matches) {
        var toque = null;
        mensagens.addEventListener('touchstart', function (evento) {
            var balao = evento.target.closest('.crm-msg');
            if (!balao || !balao.querySelector('[data-responder]') || evento.touches.length !== 1
                || evento.target.closest('audio, video, button, a, .crm-reacoes')) { toque = null; return; }
            toque = { balao: balao, x: evento.touches[0].clientX, y: evento.touches[0].clientY, dx: 0, lado: null };
        }, { passive: true });
        mensagens.addEventListener('touchmove', function (evento) {
            if (!toque) return;
            var dx = evento.touches[0].clientX - toque.x;
            var dy = evento.touches[0].clientY - toque.y;
            if (toque.lado === null && (Math.abs(dx) > 8 || Math.abs(dy) > 8)) toque.lado = Math.abs(dx) > Math.abs(dy) ? 'x' : 'y';
            if (toque.lado !== 'x') return;
            toque.dx = Math.max(0, Math.min(dx, 90));
            toque.balao.style.transform = 'translateX(' + toque.dx + 'px)';
            toque.balao.classList.toggle('crm-msg--puxando', toque.dx >= 60);
        }, { passive: true });
        var soltarToque = function () {
            if (!toque) return;
            var balao = toque.balao;
            var responder = toque.dx >= 60 ? balao.querySelector('[data-responder]') : null;
            balao.style.transform = '';
            balao.classList.remove('crm-msg--puxando');
            toque = null;
            if (responder) {
                if (navigator.vibrate) navigator.vibrate(15);
                citar(responder);
            }
        };
        mensagens.addEventListener('touchend', soltarToque);
        mensagens.addEventListener('touchcancel', soltarToque);
    }

    // ── Transferir a conversa ───────────────────────────────────────────────────
    var transferir = document.getElementById('crm-transferir');
    if (transferir) {
        transferir.addEventListener('toggle', function () {
            if (transferir.open) {
                var escolha = transferir.querySelector('select');
                if (escolha) escolha.focus();
            }
        });
        document.addEventListener('click', function (evento) {
            if (!transferir.open) return;
            if (evento.target.closest('[data-fechar-transferir]') || !transferir.contains(evento.target)) transferir.open = false;
        });
        document.addEventListener('keydown', function (evento) {
            if (evento.key === 'Escape' && transferir.open) {
                transferir.open = false;
                transferir.querySelector('summary').focus();
            }
        });
    }

    // ── Menu com botões (envio sem recarregar) ──────────────────────────────────
    document.querySelectorAll('.crm-form-menu-ajax').forEach(function (formulario) {
        formulario.addEventListener('submit', function (evento) {
            evento.preventDefault();
            var botao = formulario.querySelector('button[type="submit"]');
            if (botao) botao.disabled = true;
            postar(new FormData(formulario)).then(function (resposta) {
                if (botao) botao.disabled = false;
                avisar(resposta.mensagem || (resposta.ok ? 'Menu enviado.' : 'Não deu para enviar o menu.'), resposta.ok ? 'ok' : 'erro');
                if (resposta.ok) {
                    var det = document.getElementById('crm-detalhe-menu');
                    if (det) det.open = false;
                    atualizar(true);
                }
            });
        });
    });

    // ── Mensagem agendada (atalhos de horário + puxa texto do compositor) ───────
    var detalheAgendar = document.getElementById('crm-detalhe-agendar');
    var campoAgendarTexto = document.getElementById('crm-agendar-texto');
    var campoAgendarEm = document.getElementById('crm-agendar-em');
    if (detalheAgendar) {
        detalheAgendar.addEventListener('toggle', function () {
            if (detalheAgendar.open && texto && campoAgendarTexto && campoAgendarTexto.value.trim() === '' && texto.value.trim() !== '') {
                campoAgendarTexto.value = texto.value.trim();
            }
        });
        detalheAgendar.querySelectorAll('[data-hora-agendar]').forEach(function (botao) {
            botao.addEventListener('click', function () {
                if (campoAgendarEm) campoAgendarEm.value = botao.getAttribute('data-hora-agendar');
            });
        });
    }

    // ── Respostas sugeridas por IA ──────────────────────────────────────────────
    var botaoIa = document.getElementById('crm-botao-ia');
    var painelIa = document.getElementById('crm-ia-painel');
    var listaIa = document.getElementById('crm-ia-lista');
    var fecharIa = document.getElementById('crm-ia-fechar');
    if (fecharIa && painelIa) {
        fecharIa.addEventListener('click', function () { painelIa.hidden = true; });
    }
    if (botaoIa && painelIa && listaIa) {
        botaoIa.addEventListener('click', function () {
            botaoIa.disabled = true;
            painelIa.hidden = false;
            listaIa.innerHTML = '<p class="crm-ajuda"><i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Gerando sugestões a partir da conversa e do cardápio…</p>';
            postar({ acao: 'sugerir_ia', conversa_id: cfg.conversaId }).then(function (resposta) {
                botaoIa.disabled = false;
                if (!resposta.ok || !Array.isArray(resposta.sugestoes) || !resposta.sugestoes.length) {
                    painelIa.hidden = true;
                    avisar(resposta.mensagem || 'Não foi possível gerar sugestões agora.', 'erro');
                    return;
                }
                listaIa.innerHTML = '';
                resposta.sugestoes.forEach(function (sug) {
                    var btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'crm-ia-opcao';
                    var titulo = document.createElement('strong');
                    titulo.textContent = sug.titulo || 'Sugestão';
                    var corpo = document.createElement('span');
                    corpo.textContent = sug.texto || '';
                    btn.appendChild(titulo);
                    btn.appendChild(corpo);
                    btn.addEventListener('click', function () {
                        if (texto) {
                            texto.value = sug.texto || '';
                            texto.focus();
                            atualizarContador();
                            ajustarAltura();
                            salvarRascunho();
                        }
                        painelIa.hidden = true;
                    });
                    listaIa.appendChild(btn);
                });
            });
        });
    }

    // Funções usadas pelo crm-midia.js (fotos, figurinhas e áudios).
    window.CrmApi = {
        postar: postar,
        avisar: avisar,
        atualizar: function () { atualizar(true); },
        criarBalaoPendente: criarBalaoPendente,
        salvarRascunho: salvarRascunho,
        ajustarAltura: ajustarAltura,
        atualizarContador: atualizarContador,
        limparCitacao: limparCitacao
    };
})();
