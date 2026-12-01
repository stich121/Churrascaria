/*
 * Emojis do CRM (crm.php): seletor com todos os emojis (busca em português, tom de pele e recentes),
 * sugestões ao digitar ":nome", reações nas mensagens e desenho colorido de todos os emojis
 * (fonte Noto Color Emoji: o Windows sozinho não desenha bandeiras nem os emojis mais novos).
 * Carrega depois do crm.js e usa window.CrmApi e window.CrmConfig.
 * A lista de emojis (crm-emojis-dados.js, ~200 KB) só é baixada quando alguém abre o seletor ou digita ":".
 */
(function () {
    'use strict';

    var cfg = window.CrmConfig || {};
    var api = window.CrmApi || {};
    var VERSAO_DADOS = '20261201-1';
    var CHAVE_RECENTES = 'crm-emojis-recentes';
    var CHAVE_TOM = 'crm-emojis-tom';
    var MAX_RECENTES = 36;
    var REACOES_RAPIDAS = ['👍', '❤\uFE0F', '😂', '😮', '😢', '🙏'];
    var ABAS = [
        { nome: 'Recentes', icone: 'fa-regular fa-clock' },
        { nome: 'Smileys e pessoas', icone: 'fa-regular fa-face-smile' },
        { nome: 'Animais e natureza', icone: 'fa-solid fa-paw' },
        { nome: 'Comidas e bebidas', icone: 'fa-solid fa-burger' },
        { nome: 'Atividades', icone: 'fa-regular fa-futbol' },
        { nome: 'Viagens e lugares', icone: 'fa-solid fa-plane' },
        { nome: 'Objetos', icone: 'fa-regular fa-lightbulb' },
        { nome: 'Símbolos', icone: 'fa-solid fa-icons' },
        { nome: 'Bandeiras', icone: 'fa-regular fa-flag' }
    ];
    var TONS = [
        { nome: 'Tom padrão', cor: '#ffc83d' },
        { nome: 'Pele clara', cor: '#f7dece' },
        { nome: 'Pele morena clara', cor: '#e0bb95' },
        { nome: 'Pele morena', cor: '#bf8f68' },
        { nome: 'Pele morena escura', cor: '#9b643d' },
        { nome: 'Pele escura', cor: '#594539' }
    ];

    var texto = document.getElementById('crm-texto');

    function guardar(chave, valor) {
        try { localStorage.setItem(chave, JSON.stringify(valor)); } catch (e) { /* navegador sem espaço ou privado */ }
    }
    function ler(chave, padrao) {
        try {
            var valor = JSON.parse(localStorage.getItem(chave));
            return valor === null || valor === undefined ? padrao : valor;
        } catch (e) {
            return padrao;
        }
    }
    function escapar(valor) {
        return String(valor).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function semAcento(valor) {
        return String(valor).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    }
    function avisar(mensagem, tipo) {
        if (api.avisar) api.avisar(mensagem, tipo);
    }

    // ════════════════════════════════════════════════════════════════════════
    // Desenho dos emojis nas mensagens, na lista e no título (span.crm-emoji)
    // ════════════════════════════════════════════════════════════════════════
    // Um emoji completo: tecla (1\uFE0F\u20E3), bandeira (🇧🇷), bandeira de região (🏴󠁧󠁢󠁥󠁮󠁧󠁿) ou figura com tom/ZWJ (👩🏽\u200D🍳).
    var REGEX_EMOJI = /[#*0-9]\uFE0F?\u20E3|\p{Regional_Indicator}{2}|\p{Extended_Pictographic}(?:\uFE0F|\p{Emoji_Modifier})?(?:[\u{E0020}-\u{E007E}]+\u{E007F})?(?:\u200D\p{Extended_Pictographic}(?:\uFE0F|\p{Emoji_Modifier})?)*/gu;
    var SELETOR_TEXTOS = '.crm-msg-texto, .crm-item-previa, .crm-item-nome, .crm-conversa-titulo';

    /** ©, ®, ™, setas e afins sem o seletor de emoji (U+FE0F) continuam como texto, como no WhatsApp. */
    function ehEmojiDeVerdade(trecho) {
        var codigo = trecho.codePointAt(0);
        return trecho.length > 1 && trecho !== String.fromCodePoint(codigo) || codigo >= 0x2300 || trecho.indexOf('\uFE0F') !== -1;
    }

    function marcarTexto(no) {
        var valor = no.nodeValue;
        REGEX_EMOJI.lastIndex = 0;
        if (!REGEX_EMOJI.test(valor)) return;
        REGEX_EMOJI.lastIndex = 0;

        var fragmento = document.createDocumentFragment();
        var ultimo = 0;
        var achou = false;
        valor.replace(REGEX_EMOJI, function (trecho, posicao) {
            if (!ehEmojiDeVerdade(trecho)) return trecho;
            achou = true;
            if (posicao > ultimo) fragmento.appendChild(document.createTextNode(valor.slice(ultimo, posicao)));
            var span = document.createElement('span');
            span.className = 'crm-emoji';
            span.textContent = trecho;
            fragmento.appendChild(span);
            ultimo = posicao + trecho.length;
            return trecho;
        });
        if (!achou) return;
        if (ultimo < valor.length) fragmento.appendChild(document.createTextNode(valor.slice(ultimo)));
        no.parentNode.replaceChild(fragmento, no);
    }

    /** Mensagem só com 1 a 3 emojis aparece grande, como no app do WhatsApp. */
    function marcarSoEmoji(elemento) {
        if (!elemento.classList.contains('crm-msg-texto')) return;
        var emojis = elemento.querySelectorAll('.crm-emoji');
        var resto = elemento.textContent.replace(/\s+/g, '');
        var soEmoji = emojis.length > 0 && emojis.length <= 3 && Array.prototype.every.call(elemento.childNodes, function (filho) {
            return filho.nodeType === 3 ? filho.nodeValue.trim() === '' : filho.classList && filho.classList.contains('crm-emoji');
        }) && resto !== '';
        elemento.classList.toggle('crm-msg-texto--emoji', soEmoji);
        if (soEmoji) elemento.setAttribute('data-emojis', String(emojis.length));
    }

    function marcarElemento(elemento) {
        if (elemento.hasAttribute('data-emojis-ok') && !elemento.classList.contains('crm-msg--pendente')) return;
        elemento.setAttribute('data-emojis-ok', '');
        var caminhante = document.createTreeWalker(elemento, NodeFilter.SHOW_TEXT, {
            acceptNode: function (no) {
                return no.parentNode.closest('.crm-emoji') ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT;
            }
        });
        var nos = [];
        while (caminhante.nextNode()) nos.push(caminhante.currentNode);
        nos.forEach(marcarTexto);
        marcarSoEmoji(elemento);
    }

    function marcarDentro(raiz) {
        if (!raiz || raiz.nodeType !== 1 || raiz.classList.contains('crm-emoji')) return;
        if (raiz.matches(SELETOR_TEXTOS)) marcarElemento(raiz);
        raiz.querySelectorAll(SELETOR_TEXTOS).forEach(marcarElemento);
    }

    marcarDentro(document.body);
    // A lista e o histórico são trocados pelo crm.js a cada atualização: marca o que entrar de novo.
    var pendentesMarcar = [];
    var marcacaoAgendada = false;
    new MutationObserver(function (mudancas) {
        mudancas.forEach(function (mudanca) {
            mudanca.addedNodes.forEach(function (no) {
                if (no.nodeType === 1 && !no.classList.contains('crm-emoji')) pendentesMarcar.push(no);
            });
        });
        if (pendentesMarcar.length && !marcacaoAgendada) {
            marcacaoAgendada = true;
            window.requestAnimationFrame(function () {
                marcacaoAgendada = false;
                var lote = pendentesMarcar;
                pendentesMarcar = [];
                lote.forEach(function (no) { if (no.isConnected) marcarDentro(no); });
            });
        }
    }).observe(document.body, { childList: true, subtree: true });

    // ════════════════════════════════════════════════════════════════════════
    // Dados (crm-emojis-dados.js, carregado na primeira vez)
    // ════════════════════════════════════════════════════════════════════════
    var dados = null; // [aba 1..8] => [{ e, n, b, t: [5 tons] | null }]
    var todos = [];
    var carregando = null;

    function carregarDados() {
        if (dados) return Promise.resolve(dados);
        if (carregando) return carregando;
        carregando = new Promise(function (resolver, rejeitar) {
            var script = document.createElement('script');
            script.src = 'crm-emojis-dados.js?v=' + VERSAO_DADOS;
            script.onload = function () {
                var brutos = window.CrmEmojisDados || [];
                dados = brutos.map(function (aba) {
                    return aba.split('\n').map(function (linha) {
                        var campos = linha.split('\t');
                        return { e: campos[0], n: campos[1], b: campos[2], t: campos[3] ? campos[3].split(' ') : null };
                    });
                });
                todos = [].concat.apply([], dados);
                resolver(dados);
            };
            script.onerror = function () {
                carregando = null;
                rejeitar(new Error('dados'));
            };
            document.head.appendChild(script);
        });
        return carregando;
    }

    var tom = Math.max(0, Math.min(5, parseInt(ler(CHAVE_TOM, 0), 10) || 0));

    function comTom(item) {
        return tom > 0 && item.t ? item.t[tom - 1] : item.e;
    }

    function buscar(termo, limite) {
        var partes = semAcento(termo).trim().split(/\s+/).filter(Boolean);
        if (!partes.length) return [];
        var achados = [];
        for (var i = 0; i < todos.length && achados.length < limite; i++) {
            var item = todos[i];
            var nomeLimpo = semAcento(item.n);
            var ok = partes.every(function (parte) { return item.b.indexOf(parte) !== -1; });
            if (ok) achados.push({ item: item, peso: nomeLimpo.indexOf(partes[0]) === 0 ? 0 : (('|' + item.b).indexOf('|' + partes[0]) !== -1 ? 1 : 2) });
        }
        return achados.sort(function (a, b) { return a.peso - b.peso; }).map(function (achado) { return achado.item; });
    }

    function lembrarRecente(emoji) {
        var recentes = ler(CHAVE_RECENTES, []).filter(function (e) { return e !== emoji; });
        recentes.unshift(emoji);
        guardar(CHAVE_RECENTES, recentes.slice(0, MAX_RECENTES));
    }

    // ════════════════════════════════════════════════════════════════════════
    // Seletor (um painel só, para o compositor e para as reações)
    // ════════════════════════════════════════════════════════════════════════
    var painel = document.createElement('div');
    painel.className = 'crm-emojis';
    painel.id = 'crm-emojis';
    painel.hidden = true;
    painel.setAttribute('role', 'dialog');
    painel.setAttribute('aria-label', 'Emojis');
    painel.innerHTML =
        '<div class="crm-emojis-topo">'
        + '<input type="search" class="crm-emojis-busca" placeholder="Buscar emoji (ex.: coração, carne, obrigado)" aria-label="Buscar emoji" autocomplete="off">'
        + '<div class="crm-emojis-tons" role="radiogroup" aria-label="Tom de pele">'
        + TONS.map(function (t, i) {
            return '<button type="button" role="radio" class="crm-emojis-tom" data-tom="' + i + '" title="' + escapar(t.nome) + '" aria-label="' + escapar(t.nome) + '" style="--cor-tom:' + t.cor + '"></button>';
        }).join('')
        + '</div></div>'
        + '<div class="crm-emojis-abas" role="tablist" aria-label="Categorias">'
        + ABAS.map(function (aba, i) {
            return '<button type="button" role="tab" class="crm-emojis-aba" data-aba="' + i + '" title="' + escapar(aba.nome) + '" aria-label="' + escapar(aba.nome) + '"><i class="' + aba.icone + '" aria-hidden="true"></i></button>';
        }).join('')
        + '</div>'
        + '<div class="crm-emojis-aviso" hidden></div>'
        + '<div class="crm-emojis-grade" tabindex="-1"><p class="crm-ajuda">Carregando emojis…</p></div>'
        + '<div class="crm-emojis-rodape" aria-live="polite"><span class="crm-emojis-amostra crm-emoji"></span><span class="crm-emojis-nome">Passe o mouse num emoji para ver o nome</span></div>';
    document.body.appendChild(painel);

    var campoBusca = painel.querySelector('.crm-emojis-busca');
    var grade = painel.querySelector('.crm-emojis-grade');
    var aviso = painel.querySelector('.crm-emojis-aviso');
    var amostra = painel.querySelector('.crm-emojis-amostra');
    var nomeAmostra = painel.querySelector('.crm-emojis-nome');

    // modo: 'texto' (entra no campo de mensagem, o painel fica aberto) ou 'reacao' (reage e fecha).
    var modo = 'texto';
    var mensagemReacao = null;
    var ancora = null;
    var botaoAberto = null;

    function botaoEmoji(emoji, nome) {
        return '<button type="button" class="crm-emoji-opcao crm-emoji" data-e="' + escapar(emoji) + '" title="' + escapar(nome) + '">' + emoji + '</button>';
    }

    function nomeDoEmoji(emoji) {
        for (var i = 0; i < todos.length; i++) {
            if (todos[i].e === emoji || (todos[i].t && todos[i].t.indexOf(emoji) !== -1)) return todos[i].n;
        }
        return '';
    }

    function desenharGrade() {
        if (!dados) return;
        var termo = campoBusca.value.trim();
        var html = '';
        if (termo !== '') {
            var achados = buscar(termo, 240);
            html = '<h4 class="crm-emojis-secao">Resultados</h4><div class="crm-emojis-itens">'
                + achados.map(function (item) { return botaoEmoji(comTom(item), item.n); }).join('') + '</div>';
            if (!achados.length) html = '<p class="crm-ajuda">Nenhum emoji com "' + escapar(termo) + '".</p>';
        } else {
            var recentes = ler(CHAVE_RECENTES, []);
            html += '<h4 class="crm-emojis-secao" data-secao="0">Recentes</h4><div class="crm-emojis-itens">'
                + (recentes.length
                    ? recentes.map(function (e) { return botaoEmoji(e, nomeDoEmoji(e)); }).join('')
                    : '<p class="crm-ajuda">Os emojis que você usar aparecem aqui.</p>')
                + '</div>';
            dados.forEach(function (itens, indice) {
                html += '<h4 class="crm-emojis-secao" data-secao="' + (indice + 1) + '">' + escapar(ABAS[indice + 1].nome) + '</h4><div class="crm-emojis-itens">'
                    + itens.map(function (item) { return botaoEmoji(comTom(item), item.n); }).join('') + '</div>';
            });
        }
        grade.innerHTML = html;
        grade.scrollTop = 0;
        marcarAba(termo !== '' ? -1 : 0);
    }

    function marcarAba(indice) {
        painel.querySelectorAll('.crm-emojis-aba').forEach(function (aba, i) {
            aba.classList.toggle('is-ativa', i === indice);
            aba.setAttribute('aria-selected', i === indice ? 'true' : 'false');
        });
    }

    function marcarTom() {
        painel.querySelectorAll('.crm-emojis-tom').forEach(function (botao, i) {
            botao.classList.toggle('is-ativo', i === tom);
            botao.setAttribute('aria-checked', i === tom ? 'true' : 'false');
        });
    }
    marcarTom();

    function posicionar(elemento, caixa, largura) {
        var altura = elemento.offsetHeight || 380;
        var esquerda = Math.max(12, Math.min(caixa.left, window.innerWidth - largura - 12));
        elemento.style.left = esquerda + 'px';
        if (caixa.top - altura - 8 >= 8 || caixa.top > window.innerHeight / 2) {
            elemento.style.top = '';
            elemento.style.bottom = (window.innerHeight - caixa.top + 8) + 'px';
        } else {
            elemento.style.bottom = '';
            elemento.style.top = (caixa.bottom + 8) + 'px';
        }
    }

    function abrirSeletor(novoModo, alvo, mensagemId) {
        fecharBarraReacao();
        modo = novoModo;
        mensagemReacao = mensagemId || null;
        ancora = alvo;
        botaoAberto = alvo && alvo.id === 'crm-botao-emojis' ? alvo : null;
        if (botaoAberto) botaoAberto.setAttribute('aria-expanded', 'true');
        painel.classList.toggle('crm-emojis--reacao', modo === 'reacao');
        aviso.hidden = true;
        if (modo === 'reacao' && cfg.canal === 'instagram') {
            aviso.hidden = false;
            aviso.textContent = 'No Instagram, a API da Meta só deixa reagir com ❤\uFE0F.';
        }
        campoBusca.value = '';
        painel.hidden = false;
        posicionar(painel, alvo.getBoundingClientRect(), painel.offsetWidth);
        carregarDados().then(function () {
            desenharGrade();
            posicionar(painel, alvo.getBoundingClientRect(), painel.offsetWidth);
        }).catch(function () {
            grade.innerHTML = '<p class="crm-ajuda">Não foi possível carregar os emojis. Confira a internet e tente de novo.</p>';
        });
        if (window.matchMedia('(min-width: 901px)').matches) campoBusca.focus();
    }

    function fecharSeletor() {
        if (painel.hidden) return;
        painel.hidden = true;
        if (botaoAberto) botaoAberto.setAttribute('aria-expanded', 'false');
        botaoAberto = null;
    }

    // Onde o cursor estava no campo de mensagem (o foco vai para o seletor enquanto ele está aberto).
    var selecao = null;
    if (texto) {
        ['keyup', 'click', 'select', 'blur', 'input'].forEach(function (tipo) {
            texto.addEventListener(tipo, function () {
                selecao = { inicio: texto.selectionStart, fim: texto.selectionEnd };
            });
        });
    }

    function inserirEmoji(emoji, inicio, fim) {
        if (!texto) {
            avisar('Aqui não dá para escrever: o prazo de resposta passou.', 'erro');
            return;
        }
        if (typeof inicio !== 'number') {
            inicio = selecao ? selecao.inicio : texto.value.length;
            fim = selecao ? selecao.fim : texto.value.length;
        }
        var limite = cfg.limite || 4096;
        if (texto.value.length - (fim - inicio) + emoji.length > limite) {
            avisar('A mensagem chegou ao limite de ' + limite + ' caracteres.', 'erro');
            return;
        }
        texto.value = texto.value.slice(0, inicio) + emoji + texto.value.slice(fim);
        var posicao = inicio + emoji.length;
        selecao = { inicio: posicao, fim: posicao };
        texto.focus({ preventScroll: true });
        texto.setSelectionRange(posicao, posicao);
        // Avisa o crm.js e o crm-midia.js (contador, rascunho, altura e o botão do microfone).
        texto.dispatchEvent(new Event('input', { bubbles: true }));
        lembrarRecente(emoji);
    }

    function reagir(mensagemId, emoji) {
        if (!mensagemId || !cfg.conversaId || !api.postar) return;
        var balao = document.querySelector('.crm-msg[data-mensagem="' + mensagemId + '"]');
        if (balao) balao.classList.add('crm-msg--reagindo');
        api.postar({ acao: 'reagir', conversa_id: cfg.conversaId, mensagem_id: mensagemId, emoji: emoji }).then(function (resposta) {
            if (balao) balao.classList.remove('crm-msg--reagindo');
            if (!resposta.ok) {
                if (resposta.mensagem) avisar(resposta.mensagem, 'erro');
                return;
            }
            if (emoji) lembrarRecente(emoji);
            if (api.atualizar) api.atualizar();
        });
    }

    function reacaoAtual(mensagemId) {
        var atual = document.querySelector('.crm-msg[data-mensagem="' + mensagemId + '"] .crm-reacao--equipe');
        return atual ? atual.textContent.trim() : '';
    }

    function escolher(emoji) {
        if (modo === 'reacao') {
            var id = mensagemReacao;
            fecharSeletor();
            reagir(id, emoji === reacaoAtual(id) ? '' : emoji);
            return;
        }
        inserirEmoji(emoji);
    }

    painel.addEventListener('click', function (evento) {
        var opcao = evento.target.closest('.crm-emoji-opcao');
        if (opcao) {
            escolher(opcao.getAttribute('data-e'));
            return;
        }
        var aba = evento.target.closest('.crm-emojis-aba');
        if (aba) {
            if (campoBusca.value !== '') {
                campoBusca.value = '';
                desenharGrade();
            }
            var secao = grade.querySelector('[data-secao="' + aba.getAttribute('data-aba') + '"]');
            if (secao) grade.scrollTop = secao.offsetTop - grade.offsetTop;
            marcarAba(parseInt(aba.getAttribute('data-aba'), 10));
            return;
        }
        var botaoTom = evento.target.closest('.crm-emojis-tom');
        if (botaoTom) {
            tom = parseInt(botaoTom.getAttribute('data-tom'), 10) || 0;
            guardar(CHAVE_TOM, tom);
            marcarTom();
            var rolagem = grade.scrollTop;
            desenharGrade();
            grade.scrollTop = rolagem;
        }
    });

    painel.addEventListener('mouseover', function (evento) {
        var opcao = evento.target.closest('.crm-emoji-opcao');
        if (!opcao) return;
        amostra.textContent = opcao.getAttribute('data-e');
        nomeAmostra.textContent = opcao.title || '';
    });

    var temporizadorBusca = null;
    campoBusca.addEventListener('input', function () {
        clearTimeout(temporizadorBusca);
        temporizadorBusca = setTimeout(desenharGrade, 120);
    });
    campoBusca.addEventListener('keydown', function (evento) {
        if (evento.key === 'Enter') {
            evento.preventDefault();
            var primeiro = grade.querySelector('.crm-emoji-opcao');
            if (primeiro) escolher(primeiro.getAttribute('data-e'));
        }
    });

    // A aba marcada acompanha a rolagem da grade.
    grade.addEventListener('scroll', function () {
        if (campoBusca.value !== '') return;
        var atual = 0;
        grade.querySelectorAll('[data-secao]').forEach(function (secao) {
            if (secao.offsetTop - grade.offsetTop <= grade.scrollTop + 8) atual = parseInt(secao.getAttribute('data-secao'), 10);
        });
        marcarAba(atual);
    });

    var botaoEmojis = document.getElementById('crm-botao-emojis');
    if (botaoEmojis) {
        botaoEmojis.addEventListener('click', function () {
            if (!painel.hidden && modo === 'texto') fecharSeletor();
            else abrirSeletor('texto', botaoEmojis);
        });
    }

    // ════════════════════════════════════════════════════════════════════════
    // Reações: barra rápida (👍 ❤\uFE0F 😂 😮 😢 🙏 e "+") ao clicar no rostinho do balão
    // ════════════════════════════════════════════════════════════════════════
    var barra = document.createElement('div');
    barra.className = 'crm-reacao-barra';
    barra.hidden = true;
    barra.setAttribute('role', 'dialog');
    barra.setAttribute('aria-label', 'Reagir à mensagem');
    document.body.appendChild(barra);
    var mensagemBarra = null;

    function abrirBarraReacao(botao) {
        fecharSeletor();
        mensagemBarra = botao.getAttribute('data-reagir');
        var atual = reacaoAtual(mensagemBarra);
        var opcoes = cfg.canal === 'instagram' ? ['❤\uFE0F'] : REACOES_RAPIDAS;
        barra.innerHTML = opcoes.map(function (emoji) {
            return '<button type="button" class="crm-reacao-opcao crm-emoji' + (emoji === atual ? ' is-ativa' : '') + '" data-reacao="' + emoji + '" title="'
                + (emoji === atual ? 'Tirar a reação' : 'Reagir com ' + emoji) + '">' + emoji + '</button>';
        }).join('')
            + (cfg.canal === 'instagram' ? '<span class="crm-reacao-nota">O Instagram só aceita ❤\uFE0F</span>'
                : '<button type="button" class="crm-reacao-mais" data-reacao-mais title="Mais emojis" aria-label="Mais emojis"><i class="fa-solid fa-plus" aria-hidden="true"></i></button>');
        barra.hidden = false;
        posicionar(barra, botao.getBoundingClientRect(), barra.offsetWidth);
        ancora = botao;
        var primeiro = barra.querySelector('button');
        if (primeiro) primeiro.focus({ preventScroll: true });
    }

    function fecharBarraReacao() {
        barra.hidden = true;
    }

    barra.addEventListener('click', function (evento) {
        var opcao = evento.target.closest('[data-reacao]');
        if (opcao) {
            var emoji = opcao.getAttribute('data-reacao');
            fecharBarraReacao();
            reagir(mensagemBarra, emoji === reacaoAtual(mensagemBarra) ? '' : emoji);
            return;
        }
        if (evento.target.closest('[data-reacao-mais]')) {
            evento.stopPropagation(); // senão o clique "de fora" do document fecharia o seletor recém-aberto
            var alvo = ancora;
            fecharBarraReacao();
            abrirSeletor('reacao', alvo, mensagemBarra);
        }
    });

    document.addEventListener('click', function (evento) {
        var botaoReagir = evento.target.closest('[data-reagir]');
        if (botaoReagir) {
            evento.preventDefault();
            if (!barra.hidden && mensagemBarra === botaoReagir.getAttribute('data-reagir')) fecharBarraReacao();
            else abrirBarraReacao(botaoReagir);
            return;
        }
        var tirar = evento.target.closest('[data-tirar-reacao]');
        if (tirar) {
            evento.preventDefault();
            reagir(tirar.getAttribute('data-tirar-reacao'), '');
            return;
        }
        if (!barra.hidden && !barra.contains(evento.target)) fecharBarraReacao();
        if (!painel.hidden && !painel.contains(evento.target) && !(botaoEmojis && botaoEmojis.contains(evento.target))) fecharSeletor();
    });

    document.addEventListener('keydown', function (evento) {
        if (evento.key !== 'Escape') return;
        if (!painel.hidden) {
            var voltar = modo === 'texto';
            fecharSeletor();
            if (voltar && texto) texto.focus();
        }
        fecharBarraReacao();
    });

    window.addEventListener('resize', function () {
        if (!painel.hidden && ancora && ancora.isConnected) posicionar(painel, ancora.getBoundingClientRect(), painel.offsetWidth);
        fecharBarraReacao();
    });
    // O histórico rola ou é trocado pela atualização: a barra de reação perderia o lugar.
    var historico = document.getElementById('crm-mensagens');
    if (historico) historico.addEventListener('scroll', fecharBarraReacao);

    // ════════════════════════════════════════════════════════════════════════
    // ":nome" no campo de mensagem sugere emojis (setas escolhem, Enter/Tab usam, Esc fecha)
    // ════════════════════════════════════════════════════════════════════════
    if (!texto) return;

    var sugestoes = document.createElement('div');
    sugestoes.className = 'crm-emoji-sugestoes';
    sugestoes.hidden = true;
    sugestoes.setAttribute('role', 'listbox');
    sugestoes.setAttribute('aria-label', 'Emojis sugeridos');
    document.body.appendChild(sugestoes);
    var indiceSugestao = 0;
    var trechoSugestao = null;

    function fecharSugestoes() {
        sugestoes.hidden = true;
        trechoSugestao = null;
    }

    function opcoesSugestao() {
        return sugestoes.querySelectorAll('.crm-emoji-sugestao');
    }

    function marcarSugestao() {
        opcoesSugestao().forEach(function (opcao, i) {
            opcao.classList.toggle('is-ativa', i === indiceSugestao);
            opcao.setAttribute('aria-selected', i === indiceSugestao ? 'true' : 'false');
        });
    }

    function atualizarSugestoes() {
        var antes = texto.value.slice(0, texto.selectionStart);
        var achado = /(^|\s):([\p{L}\p{N}_-]{2,30})$/u.exec(antes);
        if (!achado || texto.selectionStart !== texto.selectionEnd) {
            fecharSugestoes();
            return;
        }
        var termo = achado[2].replace(/[_-]/g, ' ');
        var inicio = antes.length - achado[2].length - 1;
        carregarDados().then(function () {
            // O texto pode ter mudado enquanto a lista carregava.
            if (texto.value.slice(inicio, texto.selectionStart) !== ':' + achado[2]) return;
            var itens = buscar(termo, 8);
            if (!itens.length) {
                fecharSugestoes();
                return;
            }
            trechoSugestao = { inicio: inicio, fim: texto.selectionStart };
            indiceSugestao = 0;
            sugestoes.innerHTML = itens.map(function (item) {
                var emoji = comTom(item);
                return '<button type="button" role="option" class="crm-emoji-sugestao" data-e="' + escapar(emoji) + '" tabindex="-1">'
                    + '<span class="crm-emoji">' + emoji + '</span><span>' + escapar(item.n) + '</span></button>';
            }).join('');
            marcarSugestao();
            sugestoes.hidden = false;
            var caixa = texto.getBoundingClientRect();
            sugestoes.style.left = Math.max(12, caixa.left) + 'px';
            sugestoes.style.bottom = (window.innerHeight - caixa.top + 6) + 'px';
        }).catch(fecharSugestoes);
    }

    function usarSugestao(opcao) {
        if (!opcao || !trechoSugestao) return;
        var trecho = trechoSugestao;
        fecharSugestoes();
        inserirEmoji(opcao.getAttribute('data-e'), trecho.inicio, trecho.fim);
    }

    texto.addEventListener('input', function () {
        if (texto.value.indexOf(':') === -1) {
            fecharSugestoes();
            return;
        }
        atualizarSugestoes();
    });
    texto.addEventListener('blur', function () { setTimeout(fecharSugestoes, 150); });
    sugestoes.addEventListener('mousedown', function (evento) { evento.preventDefault(); }); // mantém o foco no texto
    sugestoes.addEventListener('click', function (evento) {
        usarSugestao(evento.target.closest('.crm-emoji-sugestao'));
    });

    // Fase de captura: chega antes do Enter que envia a mensagem (crm.js).
    document.addEventListener('keydown', function (evento) {
        if (evento.target !== texto || sugestoes.hidden) return;
        var total = opcoesSugestao().length;
        if (evento.key === 'ArrowDown' || evento.key === 'ArrowUp') {
            evento.preventDefault();
            evento.stopPropagation();
            indiceSugestao = (indiceSugestao + (evento.key === 'ArrowDown' ? 1 : -1) + total) % total;
            marcarSugestao();
        } else if ((evento.key === 'Enter' && !evento.shiftKey) || evento.key === 'Tab') {
            evento.preventDefault();
            evento.stopPropagation();
            usarSugestao(opcoesSugestao()[indiceSugestao]);
        } else if (evento.key === 'Escape') {
            evento.preventDefault();
            evento.stopPropagation();
            fecharSugestoes();
        }
    }, true);
})();
