/*
 * Fotos, figurinhas, áudios, vídeos e documentos no CRM (crm.php). Carregado depois do crm.js,
 * usa as funções que ele expõe em window.CrmApi e a configuração em window.CrmConfig.
 * - Anexar: botão de clipe, arrastar para a conversa ou colar (Ctrl+V). Prévia antes de enviar; o texto
 *   digitado vira a legenda. Foto que o canal não aceita (WEBP/GIF/HEIC no WhatsApp ou grande demais)
 *   é convertida para JPG aqui no navegador.
 * - Figurinhas: painel com as já recebidas/enviadas (reenvio com um clique) e "Criar de uma imagem"
 *   (512×512 em WEBP para o WhatsApp, até 100 KB; PNG para o Instagram).
 * - Áudio: grava pelo microfone. WhatsApp só aceita OGG/Opus: o Chrome/Edge gravam WebM/Opus, então o
 *   arquivo é reembalado em OGG aqui (sem recodificar, mesma qualidade). Messenger/Instagram recebem WAV
 *   16 kHz mono (o Instagram não aceita OGG nem WebM). Safari (sem WebM) grava MP4/AAC, aceito pelos três.
 * - No histórico: foto ampliada ao clicar, velocidade do áudio (1×, 1,5×, 2×), só um áudio tocando por vez
 *   e aviso no lugar do arquivo que não abriu (expirou na Meta ou modo de teste).
 */
(function () {
    'use strict';

    var cfg = window.CrmConfig || {};
    var api = window.CrmApi;
    var mensagens = document.getElementById('crm-mensagens');
    var form = document.getElementById('crm-form-envio');
    var texto = document.getElementById('crm-texto');
    var regras = cfg.regrasMidia || {};
    var canal = cfg.canal || '';
    var NOMES_CANAL = { whatsapp: 'WhatsApp', messenger: 'Messenger', instagram: 'Instagram' };

    function tamanho(bytes) {
        return bytes >= 1048576 ? (bytes / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    function avisar(mensagem, tipo) {
        if (api) api.avisar(mensagem, tipo);
    }

    // ════════════════════════════════════════════════════════════════════════
    // Histórico: arquivo que não abriu, velocidade do áudio, foto ampliada
    // ════════════════════════════════════════════════════════════════════════
    function marcarFalha(elemento) {
        var aviso = elemento.getAttribute('data-falha');
        if (!aviso) return;
        var alvo = elemento.closest('.crm-midia-imagem, .crm-audio') || elemento;
        var span = document.createElement('span');
        span.className = 'crm-midia-falha';
        span.innerHTML = '<i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i> ';
        span.appendChild(document.createTextNode(aviso + '.'));
        if (alvo.parentNode) alvo.parentNode.replaceChild(span, alvo);
    }

    // "error" de imagem/áudio não sobe pelo DOM: escuta na fase de captura.
    document.addEventListener('error', function (evento) {
        var alvo = evento.target;
        if (alvo && alvo.getAttribute && alvo.hasAttribute('data-falha')) marcarFalha(alvo);
    }, true);

    // O que falhou antes deste script carregar.
    function conferirFalhas() {
        if (!mensagens) return;
        mensagens.querySelectorAll('img[data-falha]').forEach(function (img) {
            if (img.complete && img.naturalWidth === 0 && img.getAttribute('src')) marcarFalha(img);
        });
        mensagens.querySelectorAll('audio[data-falha], video[data-falha]').forEach(function (midia) {
            if (midia.error) marcarFalha(midia);
        });
    }

    var VELOCIDADES = [1, 1.5, 2];
    function velocidadeGuardada() {
        var valor = 1;
        try { valor = parseFloat(localStorage.getItem('crm:velocidade-audio')) || 1; } catch (e) { /* sem localStorage */ }
        return VELOCIDADES.indexOf(valor) >= 0 ? valor : 1;
    }
    function rotuloVelocidade(valor) {
        return String(valor).replace('.', ',') + '×';
    }
    function aplicarVelocidade() {
        if (!mensagens) return;
        var valor = velocidadeGuardada();
        mensagens.querySelectorAll('.crm-audio').forEach(function (caixa) {
            var audio = caixa.querySelector('audio');
            var botao = caixa.querySelector('[data-velocidade]');
            if (audio) audio.playbackRate = valor;
            if (botao) botao.textContent = rotuloVelocidade(valor);
        });
    }

    document.addEventListener('click', function (evento) {
        var botao = evento.target.closest('[data-velocidade]');
        if (!botao) return;
        var atual = velocidadeGuardada();
        var proxima = VELOCIDADES[(VELOCIDADES.indexOf(atual) + 1) % VELOCIDADES.length];
        try { localStorage.setItem('crm:velocidade-audio', String(proxima)); } catch (e) { /* segue sem guardar */ }
        aplicarVelocidade();
    });

    // Um áudio por vez; a velocidade escolhida vale para todos.
    document.addEventListener('play', function (evento) {
        var tocando = evento.target;
        if (!mensagens || !mensagens.contains(tocando)) return;
        if (tocando.tagName === 'AUDIO') tocando.playbackRate = velocidadeGuardada();
        mensagens.querySelectorAll('audio, video').forEach(function (outro) {
            if (outro !== tocando && !outro.paused) outro.pause();
        });
    }, true);

    // Foto ampliada (Esc, clique fora ou no X fecha). Ctrl/Shift+clique continua abrindo em outra aba.
    var visor = null;
    function fecharVisor() {
        if (!visor) return;
        visor.remove();
        visor = null;
    }
    function abrirVisor(endereco, descricao) {
        fecharVisor();
        visor = document.createElement('div');
        visor.className = 'crm-visor';
        visor.setAttribute('role', 'dialog');
        visor.setAttribute('aria-label', 'Imagem ampliada');
        visor.innerHTML = '<div class="crm-visor-barra"><a class="crm-visor-botao" download title="Baixar"><i class="fa-solid fa-download" aria-hidden="true"></i><span class="sr-only">Baixar</span></a>'
            + '<a class="crm-visor-botao" target="_blank" rel="noopener" title="Abrir em outra aba"><i class="fa-solid fa-up-right-from-square" aria-hidden="true"></i><span class="sr-only">Abrir em outra aba</span></a>'
            + '<button type="button" class="crm-visor-botao" data-fechar title="Fechar (Esc)"><i class="fa-solid fa-xmark" aria-hidden="true"></i><span class="sr-only">Fechar</span></button></div>';
        var links = visor.querySelectorAll('a');
        links[0].href = endereco + '&baixar=1';
        links[1].href = endereco;
        var img = document.createElement('img');
        img.src = endereco;
        img.alt = descricao || 'Imagem';
        visor.appendChild(img);
        visor.addEventListener('click', function (evento) {
            if (evento.target === visor || evento.target.closest('[data-fechar]')) fecharVisor();
        });
        document.body.appendChild(visor);
        visor.querySelector('[data-fechar]').focus();
    }
    document.addEventListener('click', function (evento) {
        var link = evento.target.closest('[data-ampliar]');
        if (!link || evento.ctrlKey || evento.metaKey || evento.shiftKey || evento.button !== 0) return;
        evento.preventDefault();
        var img = link.querySelector('img');
        abrirVisor(link.getAttribute('href'), img ? img.alt : '');
    });
    document.addEventListener('keydown', function (evento) {
        if (evento.key === 'Escape' && visor) {
            evento.stopPropagation();
            fecharVisor();
        }
    }, true);

    window.CrmMidia = {
        temAnexo: function () { return !!anexo; },
        enviar: function () { enviarAnexo(); },
        tocando: function () {
            if (!mensagens) return false;
            return Array.prototype.some.call(mensagens.querySelectorAll('audio, video'), function (midia) { return !midia.paused && !midia.ended; });
        },
        depoisDeAtualizar: function () {
            conferirFalhas();
            aplicarVelocidade();
        }
    };
    conferirFalhas();
    aplicarVelocidade();
    window.addEventListener('load', conferirFalhas);

    if (!form || !texto || !api) return; // conversa sem compositor (prazo fechado) ou sem conversa aberta

    // ════════════════════════════════════════════════════════════════════════
    // Imagens: conversão no navegador
    // ════════════════════════════════════════════════════════════════════════
    function carregarImagem(arquivo) {
        return new Promise(function (resolver, rejeitar) {
            var endereco = URL.createObjectURL(arquivo);
            var img = new Image();
            img.onload = function () { resolver({ img: img, liberar: function () { URL.revokeObjectURL(endereco); } }); };
            img.onerror = function () { URL.revokeObjectURL(endereco); rejeitar(new Error('imagem')); };
            img.src = endereco;
        });
    }

    function canvasParaBlob(canvas, tipo, qualidade) {
        return new Promise(function (resolver) { canvas.toBlob(resolver, tipo, qualidade); });
    }

    // Foto em JPG, no máximo 2560 px e dentro do limite do canal.
    function converterParaJpg(arquivo, maximo) {
        return carregarImagem(arquivo).then(function (carregada) {
            var img = carregada.img;
            var lado = 2560;
            function tentar(qualidade) {
                var escala = Math.min(1, lado / Math.max(img.naturalWidth, img.naturalHeight));
                var canvas = document.createElement('canvas');
                canvas.width = Math.max(1, Math.round(img.naturalWidth * escala));
                canvas.height = Math.max(1, Math.round(img.naturalHeight * escala));
                var ctx = canvas.getContext('2d');
                ctx.fillStyle = '#fff'; // JPG não tem transparência
                ctx.fillRect(0, 0, canvas.width, canvas.height);
                ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
                return canvasParaBlob(canvas, 'image/jpeg', qualidade).then(function (blob) {
                    if (blob && blob.size <= maximo) return blob;
                    if (qualidade > 0.55) return tentar(qualidade - 0.15);
                    if (lado > 900) { lado = Math.round(lado * 0.7); return tentar(0.8); }
                    return blob;
                });
            }
            return tentar(0.86).then(function (blob) {
                carregada.liberar();
                return new File([blob], (arquivo.name || 'foto').replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' });
            });
        });
    }

    // Figurinha: 512×512 com fundo transparente. WEBP (até 100 KB) no WhatsApp/Messenger; PNG no Instagram.
    function criarFigurinha(arquivo) {
        return carregarImagem(arquivo).then(function (carregada) {
            var img = carregada.img;
            var canvas = document.createElement('canvas');
            canvas.width = 512;
            canvas.height = 512;
            var escala = Math.min(512 / img.naturalWidth, 512 / img.naturalHeight);
            var largura = Math.round(img.naturalWidth * escala);
            var altura = Math.round(img.naturalHeight * escala);
            canvas.getContext('2d').drawImage(img, Math.round((512 - largura) / 2), Math.round((512 - altura) / 2), largura, altura);
            carregada.liberar();

            if (canal === 'instagram') {
                return canvasParaBlob(canvas, 'image/png').then(function (blob) {
                    return new File([blob], 'figurinha.png', { type: 'image/png' });
                });
            }
            var qualidades = [0.92, 0.8, 0.7, 0.6, 0.5, 0.4, 0.3, 0.2];
            function tentar(indice) {
                return canvasParaBlob(canvas, 'image/webp', qualidades[indice]).then(function (blob) {
                    if (!blob || blob.type !== 'image/webp') throw new Error('sem-webp');
                    if (blob.size <= 100 * 1024 || indice === qualidades.length - 1) return blob;
                    return tentar(indice + 1);
                });
            }
            return tentar(0).then(function (blob) {
                if (blob.size > 100 * 1024) throw new Error('grande');
                return new File([blob], 'figurinha.webp', { type: 'image/webp' });
            });
        });
    }

    // ════════════════════════════════════════════════════════════════════════
    // Arquivo escolhido: prévia, validação e envio
    // ════════════════════════════════════════════════════════════════════════
    var previa = document.getElementById('crm-anexo-previa');
    var campoArquivo = document.getElementById('crm-arquivo');
    var campoFigurinha = document.getElementById('crm-arquivo-figurinha');
    var campoTipo = document.getElementById('crm-tipo-arquivo');
    var anexo = null;        // { arquivo: File, tipo: 'auto'|'sticker'|'voz', endereco: objectURL }
    var enviandoAnexo = false;
    var placeholderOriginal = texto.getAttribute('placeholder');

    var APELIDOS = { 'audio/x-m4a': 'audio/mp4', 'audio/m4a': 'audio/mp4', 'audio/x-wav': 'audio/wav', 'audio/wave': 'audio/wav', 'audio/mp3': 'audio/mpeg', 'image/jpg': 'image/jpeg' };

    function categoria(arquivo, tipo) {
        if (tipo === 'sticker') return 'sticker';
        var mime = arquivo.type || '';
        if (mime.indexOf('image/') === 0) return 'image';
        if (mime.indexOf('audio/') === 0 || tipo === 'voz') return 'audio';
        if (mime.indexOf('video/') === 0) return 'video';
        return 'document';
    }

    var ROTULOS = { image: 'Foto', sticker: 'Figurinha', audio: 'Áudio', video: 'Vídeo', document: 'Documento' };

    function limparAnexo() {
        if (anexo && anexo.endereco) URL.revokeObjectURL(anexo.endereco);
        anexo = null;
        previa.hidden = true;
        previa.innerHTML = '';
        campoArquivo.value = '';
        campoFigurinha.value = '';
        campoTipo.value = 'auto';
        texto.required = true;
        texto.setAttribute('placeholder', placeholderOriginal);
        atualizarMicrofone();
    }

    function mostrarPrevia() {
        var arquivo = anexo.arquivo;
        var tipo = categoria(arquivo, anexo.tipo);
        previa.innerHTML = '';
        previa.className = 'crm-anexo-previa crm-anexo-previa--' + tipo;

        var miniatura;
        if (tipo === 'image' || tipo === 'sticker') {
            miniatura = document.createElement('img');
            miniatura.src = anexo.endereco;
            miniatura.alt = 'Prévia';
        } else if (tipo === 'audio') {
            miniatura = document.createElement('audio');
            miniatura.controls = true;
            miniatura.src = anexo.endereco;
        } else if (tipo === 'video') {
            miniatura = document.createElement('video');
            miniatura.muted = true;
            miniatura.src = anexo.endereco;
        } else {
            miniatura = document.createElement('span');
            miniatura.className = 'crm-anexo-icone';
            miniatura.innerHTML = '<i class="fa-solid fa-file-lines" aria-hidden="true"></i>';
        }
        miniatura.classList.add('crm-anexo-miniatura');
        previa.appendChild(miniatura);

        var info = document.createElement('div');
        info.className = 'crm-anexo-info';
        var titulo = document.createElement('strong');
        titulo.textContent = ROTULOS[tipo] + (tipo === 'document' || tipo === 'video' ? ': ' + (arquivo.name || '') : '');
        var detalhe = document.createElement('span');
        var legenda = canal === 'whatsapp' && (tipo === 'image' || tipo === 'video' || tipo === 'document')
            ? 'o texto digitado vai como legenda'
            : (tipo === 'sticker' || tipo === 'audio' ? 'o texto digitado sai numa mensagem separada' : 'o texto digitado sai logo depois, em outra mensagem');
        detalhe.textContent = tamanho(arquivo.size) + ' · ' + legenda;
        info.appendChild(titulo);
        info.appendChild(detalhe);

        if (tipo === 'image' || tipo === 'sticker') {
            var alternar = document.createElement('button');
            alternar.type = 'button';
            alternar.className = 'crm-link-botao';
            alternar.innerHTML = tipo === 'sticker'
                ? '<i class="fa-regular fa-image" aria-hidden="true"></i> Enviar como foto'
                : '<i class="fa-regular fa-face-smile" aria-hidden="true"></i> Transformar em figurinha';
            alternar.addEventListener('click', function () {
                if (tipo === 'sticker') {
                    prepararArquivo(anexo.original || anexo.arquivo, 'auto');
                } else {
                    prepararArquivo(anexo.original || anexo.arquivo, 'sticker');
                }
            });
            info.appendChild(alternar);
        }
        previa.appendChild(info);

        var remover = document.createElement('button');
        remover.type = 'button';
        remover.className = 'crm-botao-ferramenta crm-anexo-remover';
        remover.title = 'Tirar o arquivo (Esc)';
        remover.setAttribute('aria-label', 'Tirar o arquivo');
        remover.innerHTML = '<i class="fa-solid fa-xmark" aria-hidden="true"></i>';
        remover.addEventListener('click', function () { limparAnexo(); texto.focus(); });
        previa.appendChild(remover);

        previa.hidden = false;
        texto.required = false;
        texto.setAttribute('placeholder', tipo === 'sticker' || tipo === 'audio' ? 'Mensagem (opcional)' : 'Legenda (opcional) · Enter envia');
        atualizarMicrofone();
        texto.focus();
    }

    /** Prepara o arquivo para o canal da conversa (converte se precisar) e mostra a prévia. */
    function prepararArquivo(arquivo, tipo) {
        if (!arquivo) return;
        tipo = tipo || 'auto';
        var original = arquivo;
        var mime = APELIDOS[arquivo.type] || arquivo.type || '';
        var cat = categoria(arquivo, tipo);
        var regra = regras[cat];

        if (!regra) {
            avisar('O ' + NOMES_CANAL[canal] + ' não aceita ' + ROTULOS[cat].toLowerCase() + ' pela API.', 'erro');
            return;
        }

        var etapa;
        if (cat === 'sticker') {
            etapa = criarFigurinha(arquivo).catch(function (erro) {
                throw new Error(erro && erro.message === 'sem-webp'
                    ? 'Este navegador não cria figurinha WEBP. Use o Chrome ou o Edge.'
                    : (erro && erro.message === 'grande' ? 'Não deu para deixar a figurinha com menos de 100 KB. Tente uma imagem mais simples.' : 'Não foi possível abrir esta imagem.'));
            });
        } else if (cat === 'image' && (regra.mimes.indexOf(mime) < 0 || arquivo.size > regra.maximo)) {
            etapa = converterParaJpg(arquivo, regra.maximo).catch(function () {
                throw new Error('Não foi possível converter esta imagem (formato que o navegador não abre, como HEIC). Salve como JPG e tente de novo.');
            });
        } else {
            etapa = Promise.resolve(arquivo);
        }

        etapa.then(function (pronto) {
            var maximo = Math.min(regra.maximo, cfg.limiteUpload || regra.maximo);
            if (pronto.size > maximo) {
                throw new Error(ROTULOS[cat] + ' grande demais (' + tamanho(pronto.size) + '). Máximo: ' + tamanho(maximo) + '.');
            }
            var mimePronto = APELIDOS[pronto.type] || pronto.type || '';
            if (cat !== 'document' && mimePronto && regra.mimes.indexOf(mimePronto) < 0 && tipo !== 'voz') {
                throw new Error('Formato não aceito pelo ' + NOMES_CANAL[canal] + '. Aceitos: ' + regra.mimes.map(function (m) { return m.split('/')[1].toUpperCase(); }).join(', ') + '.');
            }
            if (anexo && anexo.endereco) URL.revokeObjectURL(anexo.endereco);
            anexo = { arquivo: pronto, original: original, tipo: tipo, endereco: URL.createObjectURL(pronto) };
            mostrarPrevia();
        }).catch(function (erro) {
            avisar(erro.message || 'Não foi possível usar este arquivo.', 'erro');
        });
    }

    function enviarAnexo(arquivoDireto, tipoDireto) {
        var item = arquivoDireto ? { arquivo: arquivoDireto, tipo: tipoDireto } : anexo;
        if (!item || enviandoAnexo) return;
        enviandoAnexo = true;

        var cat = categoria(item.arquivo, item.tipo);
        var legenda = arquivoDireto ? '' : texto.value.trim();
        var dados = new FormData(form);
        dados.set('acao', 'enviar_midia');
        dados.set('tipo', item.tipo || 'auto');
        dados.set('texto', legenda);
        dados.delete('arquivo');
        dados.append('arquivo', item.arquivo, item.arquivo.name || ('arquivo.' + ((item.arquivo.type || '').split('/')[1] || 'bin')));

        var balao = api.criarBalaoPendente((cat === 'sticker' ? '🙂' : '📎') + ' Enviando ' + ROTULOS[cat].toLowerCase() + '…' + (legenda ? '\n' + legenda : ''));
        if (!arquivoDireto) {
            texto.value = '';
            api.salvarRascunho();
            api.atualizarContador();
            api.ajustarAltura();
            var guardado = anexo;
            anexo = null; // a prévia some na hora; volta se der erro
            previa.hidden = true;
        }

        api.postar(dados).then(function (resposta) {
            enviandoAnexo = false;
            if (resposta.ok && api.limparCitacao) api.limparCitacao();
            if (!resposta.ok) {
                if (balao) balao.remove();
                if (!arquivoDireto) {
                    anexo = guardado;
                    if (texto.value === '') texto.value = legenda;
                    mostrarPrevia();
                } else if (!anexo) {
                    // Áudio gravado que não foi: fica na prévia para ouvir e tentar de novo.
                    anexo = { arquivo: arquivoDireto, tipo: tipoDireto, endereco: URL.createObjectURL(arquivoDireto) };
                    mostrarPrevia();
                }
                if (resposta.mensagem) avisar(resposta.mensagem, 'erro');
            } else {
                if (!arquivoDireto) limparAnexo();
                if (resposta.mensagem) avisar(resposta.mensagem, 'erro'); // ex.: o arquivo foi, a legenda não
            }
            api.atualizar();
        });
    }

    document.getElementById('crm-botao-anexo').addEventListener('click', function () { campoArquivo.click(); });
    campoArquivo.addEventListener('change', function () {
        if (campoArquivo.files && campoArquivo.files[0]) prepararArquivo(campoArquivo.files[0], 'auto');
    });
    campoFigurinha.addEventListener('change', function () {
        if (campoFigurinha.files && campoFigurinha.files[0]) prepararArquivo(campoFigurinha.files[0], 'sticker');
        fecharFigurinhas();
    });

    // Colar uma imagem (print, foto copiada) no campo de texto.
    texto.addEventListener('paste', function (evento) {
        var itens = evento.clipboardData && evento.clipboardData.files;
        if (itens && itens.length) {
            evento.preventDefault();
            prepararArquivo(itens[0], 'auto');
        }
    });

    // Arrastar o arquivo para a conversa.
    var colunaConversa = form.closest('.crm-coluna-conversa');
    if (colunaConversa) {
        var profundidade = 0;
        colunaConversa.addEventListener('dragenter', function (evento) {
            if (!evento.dataTransfer || Array.prototype.indexOf.call(evento.dataTransfer.types, 'Files') < 0) return;
            profundidade++;
            colunaConversa.classList.add('crm-soltar-arquivo');
        });
        colunaConversa.addEventListener('dragover', function (evento) {
            if (evento.dataTransfer && Array.prototype.indexOf.call(evento.dataTransfer.types, 'Files') >= 0) evento.preventDefault();
        });
        colunaConversa.addEventListener('dragleave', function () {
            profundidade = Math.max(0, profundidade - 1);
            if (profundidade === 0) colunaConversa.classList.remove('crm-soltar-arquivo');
        });
        colunaConversa.addEventListener('drop', function (evento) {
            profundidade = 0;
            colunaConversa.classList.remove('crm-soltar-arquivo');
            if (!evento.dataTransfer || !evento.dataTransfer.files.length) return;
            evento.preventDefault();
            prepararArquivo(evento.dataTransfer.files[0], 'auto');
        });
    }

    texto.addEventListener('keydown', function (evento) {
        if (evento.key === 'Escape' && anexo) {
            evento.preventDefault();
            limparAnexo();
        }
    });
    texto.addEventListener('input', atualizarMicrofone);

    // ════════════════════════════════════════════════════════════════════════
    // Painel de figurinhas
    // ════════════════════════════════════════════════════════════════════════
    var painel = document.getElementById('crm-figurinhas');
    var grade = document.getElementById('crm-figurinhas-grade');
    var botaoFigurinhas = document.getElementById('crm-botao-figurinhas');
    var figurinhasCarregadas = false;

    function fecharFigurinhas() {
        painel.hidden = true;
        botaoFigurinhas.setAttribute('aria-expanded', 'false');
    }

    function carregarFigurinhas() {
        grade.innerHTML = '<p class="crm-ajuda">Carregando…</p>';
        fetch('crm.php?acao=figurinhas', { credentials: 'same-origin' })
            .then(function (resposta) { return resposta.json(); })
            .then(function (ids) {
                figurinhasCarregadas = true;
                grade.innerHTML = '';
                if (!ids.length) {
                    grade.innerHTML = '<p class="crm-ajuda">Nenhuma figurinha ainda. As que os clientes mandarem e as que você criar aparecem aqui.</p>';
                    return;
                }
                ids.forEach(function (id) {
                    var botao = document.createElement('button');
                    botao.type = 'button';
                    botao.className = 'crm-figurinha-opcao';
                    botao.title = 'Enviar esta figurinha';
                    var img = document.createElement('img');
                    img.src = 'crm-midia.php?m=' + id;
                    img.alt = 'Figurinha';
                    img.loading = 'lazy';
                    img.addEventListener('error', function () { botao.remove(); });
                    botao.appendChild(img);
                    botao.addEventListener('click', function () {
                        fecharFigurinhas();
                        var balao = api.criarBalaoPendente('🙂 Enviando figurinha…');
                        api.postar({ acao: 'enviar_figurinha', conversa_id: cfg.conversaId, figurinha_id: id }).then(function (resposta) {
                            if (!resposta.ok) {
                                if (balao) balao.remove();
                                if (resposta.mensagem) avisar(resposta.mensagem, 'erro');
                            }
                            api.atualizar();
                        });
                    });
                    grade.appendChild(botao);
                });
            })
            .catch(function () { grade.innerHTML = '<p class="crm-ajuda">Não foi possível carregar as figurinhas.</p>'; });
    }

    botaoFigurinhas.addEventListener('click', function () {
        var abrir = painel.hidden;
        painel.hidden = !abrir;
        botaoFigurinhas.setAttribute('aria-expanded', abrir ? 'true' : 'false');
        if (abrir) {
            posicionarFigurinhas();
            carregarFigurinhas();
        }
    });
    function posicionarFigurinhas() {
        var caixa = botaoFigurinhas.getBoundingClientRect();
        var largura = Math.min(360, window.innerWidth - 24);
        painel.style.left = Math.max(12, Math.min(caixa.left, window.innerWidth - largura - 12)) + 'px';
        painel.style.bottom = (window.innerHeight - caixa.top + 8) + 'px';
    }
    window.addEventListener('resize', function () { if (!painel.hidden) posicionarFigurinhas(); });
    document.getElementById('crm-criar-figurinha').addEventListener('click', function () { campoFigurinha.click(); });
    document.addEventListener('click', function (evento) {
        if (!painel.hidden && !painel.contains(evento.target) && !botaoFigurinhas.contains(evento.target)) fecharFigurinhas();
    });
    document.addEventListener('keydown', function (evento) {
        if (evento.key === 'Escape' && !painel.hidden) fecharFigurinhas();
    });

    // ════════════════════════════════════════════════════════════════════════
    // Gravação de áudio
    // ════════════════════════════════════════════════════════════════════════
    var botaoMicrofone = document.getElementById('crm-botao-microfone');
    var barra = document.getElementById('crm-gravacao');
    var tempoGravacao = document.getElementById('crm-gravacao-tempo');
    var onda = document.getElementById('crm-gravacao-onda');
    var gravacao = null;     // { gravador, fluxo, partes, inicio, relogio, contexto, enviar }
    var LIMITE_GRAVACAO = 10 * 60 * 1000;
    var podeGravar = !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.MediaRecorder && regras.audio);

    // Microfone no lugar do avião quando não há texto nem arquivo (como no app do WhatsApp).
    function atualizarMicrofone() {
        if (!podeGravar) return;
        var vazio = texto.value.trim() === '' && !anexo;
        botaoMicrofone.hidden = !vazio;
        form.classList.toggle('crm-form-envio--microfone', vazio);
    }
    atualizarMicrofone();

    function formatoGravacao() {
        var opcoes = canal === 'whatsapp'
            ? ['audio/ogg;codecs=opus', 'audio/webm;codecs=opus', 'audio/mp4']
            : ['audio/webm;codecs=opus', 'audio/ogg;codecs=opus', 'audio/mp4'];
        // MP4 só em último caso: no Chrome ele sai com Opus por dentro (o Instagram não toca); no Safari sai AAC.
        for (var i = 0; i < opcoes.length; i++) {
            if (MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(opcoes[i])) return opcoes[i];
        }
        return '';
    }

    function relogio() {
        var passado = Date.now() - gravacao.inicio;
        var segundos = Math.floor(passado / 1000);
        tempoGravacao.textContent = Math.floor(segundos / 60) + ':' + ('0' + (segundos % 60)).slice(-2);
        if (gravacao.analisador) {
            var dados = new Uint8Array(gravacao.analisador.fftSize);
            gravacao.analisador.getByteTimeDomainData(dados);
            var pico = 0;
            for (var i = 0; i < dados.length; i++) pico = Math.max(pico, Math.abs(dados[i] - 128));
            onda.style.setProperty('--nivel', Math.min(1, pico / 64).toFixed(2));
        }
        if (passado >= LIMITE_GRAVACAO) pararGravacao(true);
    }

    function iniciarGravacao() {
        if (gravacao || anexo) return;
        navigator.mediaDevices.getUserMedia({ audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true } }).then(function (fluxo) {
            var formato = formatoGravacao();
            var gravador;
            try {
                gravador = formato ? new MediaRecorder(fluxo, { mimeType: formato, audioBitsPerSecond: 32000 }) : new MediaRecorder(fluxo);
            } catch (e) {
                fluxo.getTracks().forEach(function (faixa) { faixa.stop(); });
                avisar('Este navegador não consegue gravar áudio.', 'erro');
                return;
            }
            gravacao = { gravador: gravador, fluxo: fluxo, partes: [], inicio: Date.now(), enviar: false };
            try {
                var Contexto = window.AudioContext || window.webkitAudioContext;
                gravacao.contexto = new Contexto();
                gravacao.analisador = gravacao.contexto.createAnalyser();
                gravacao.analisador.fftSize = 256;
                gravacao.contexto.createMediaStreamSource(fluxo).connect(gravacao.analisador);
            } catch (e) { /* sem o medidor de volume: grava assim mesmo */ }

            gravador.addEventListener('dataavailable', function (evento) {
                if (evento.data && evento.data.size) gravacao.partes.push(evento.data);
            });
            gravador.addEventListener('stop', finalizarGravacao);
            gravador.start(1000);
            gravacao.relogio = setInterval(relogio, 100);
            tempoGravacao.textContent = '0:00';
            barra.hidden = false;
            form.hidden = true;
            document.getElementById('crm-gravacao-enviar').focus();
        }).catch(function () {
            avisar('Sem acesso ao microfone. Libere o microfone para este site no cadeado da barra de endereço.', 'erro');
        });
    }

    function pararGravacao(enviar) {
        if (!gravacao) return;
        gravacao.enviar = enviar;
        clearInterval(gravacao.relogio);
        if (gravacao.gravador.state !== 'inactive') gravacao.gravador.stop();
        else finalizarGravacao();
    }

    function finalizarGravacao() {
        var atual = gravacao;
        if (!atual) return;
        gravacao = null;
        atual.fluxo.getTracks().forEach(function (faixa) { faixa.stop(); });
        if (atual.contexto) atual.contexto.close();
        barra.hidden = true;
        form.hidden = false;
        if (!atual.enviar) { texto.focus(); return; }
        if (Date.now() - atual.inicio < 800) {
            avisar('Áudio curto demais.', 'erro');
            return;
        }

        var mime = (atual.gravador.mimeType || atual.partes[0] && atual.partes[0].type || '').split(';')[0];
        var bruto = new Blob(atual.partes, { type: mime });
        converterAudio(bruto, mime).then(function (arquivo) {
            var regra = regras.audio;
            if (arquivo.size > Math.min(regra.maximo, cfg.limiteUpload || regra.maximo)) {
                throw new Error('Áudio grande demais (' + tamanho(arquivo.size) + '). Grave um áudio mais curto.');
            }
            enviarAnexo(arquivo, 'voz');
        }).catch(function (erro) {
            avisar(erro && erro.message ? erro.message : 'Não foi possível preparar o áudio.', 'erro');
        });
    }

    /** Deixa o áudio gravado num formato que o canal aceita. */
    function converterAudio(blob, mime) {
        if (mime === 'audio/mp4') {
            return Promise.resolve(new File([blob], 'audio.m4a', { type: 'audio/mp4' }));
        }
        if (canal === 'whatsapp') {
            if (mime === 'audio/ogg') return Promise.resolve(new File([blob], 'audio.ogg', { type: 'audio/ogg' }));
            if (mime === 'audio/webm') {
                return blob.arrayBuffer().then(function (buffer) {
                    return new File([webmParaOgg(new Uint8Array(buffer))], 'audio.ogg', { type: 'audio/ogg' });
                }).catch(function () {
                    throw new Error('Não foi possível converter o áudio para o formato do WhatsApp.');
                });
            }
            return Promise.reject(new Error('Este navegador grava num formato que o WhatsApp não aceita. Use o Chrome ou o Edge.'));
        }
        // Messenger e Instagram: WAV 16 kHz mono.
        return blob.arrayBuffer().then(paraWav).then(function (wav) {
            return new File([wav], 'audio.wav', { type: 'audio/wav' });
        }).catch(function () {
            throw new Error('Não foi possível converter o áudio.');
        });
    }

    botaoMicrofone.addEventListener('click', iniciarGravacao);
    document.getElementById('crm-gravacao-enviar').addEventListener('click', function () { pararGravacao(true); });
    document.getElementById('crm-gravacao-descartar').addEventListener('click', function () { pararGravacao(false); });
    barra.addEventListener('keydown', function (evento) {
        if (evento.key === 'Escape') { evento.preventDefault(); evento.stopPropagation(); pararGravacao(false); }
        if (evento.key === 'Enter' && evento.target.tagName !== 'BUTTON') { evento.preventDefault(); pararGravacao(true); }
    });
    window.addEventListener('beforeunload', function (evento) {
        if (gravacao) { evento.preventDefault(); evento.returnValue = ''; }
    });

    // ── WAV 16 kHz mono (Messenger/Instagram) ───────────────────────────────
    function paraWav(buffer) {
        var Contexto = window.AudioContext || window.webkitAudioContext;
        var contexto = new Contexto();
        return new Promise(function (resolver, rejeitar) {
            contexto.decodeAudioData(buffer, resolver, rejeitar);
        }).then(function (audio) {
            contexto.close();
            var taxa = 16000;
            var Offline = window.OfflineAudioContext || window.webkitOfflineAudioContext;
            var offline = new Offline(1, Math.max(1, Math.ceil(audio.duration * taxa)), taxa);
            var fonte = offline.createBufferSource();
            fonte.buffer = audio;
            fonte.connect(offline.destination);
            fonte.start(0);
            return offline.startRendering();
        }).then(function (pronto) {
            var amostras = pronto.getChannelData(0);
            var saida = new DataView(new ArrayBuffer(44 + amostras.length * 2));
            function escrever(pos, textoAscii) { for (var i = 0; i < textoAscii.length; i++) saida.setUint8(pos + i, textoAscii.charCodeAt(i)); }
            escrever(0, 'RIFF');
            saida.setUint32(4, 36 + amostras.length * 2, true);
            escrever(8, 'WAVE');
            escrever(12, 'fmt ');
            saida.setUint32(16, 16, true);
            saida.setUint16(20, 1, true);          // PCM
            saida.setUint16(22, 1, true);          // mono
            saida.setUint32(24, 16000, true);
            saida.setUint32(28, 32000, true);      // bytes por segundo
            saida.setUint16(32, 2, true);
            saida.setUint16(34, 16, true);
            escrever(36, 'data');
            saida.setUint32(40, amostras.length * 2, true);
            for (var i = 0; i < amostras.length; i++) {
                var s = Math.max(-1, Math.min(1, amostras[i]));
                saida.setInt16(44 + i * 2, s < 0 ? s * 0x8000 : s * 0x7FFF, true);
            }
            return saida.buffer;
        });
    }

    // ── WebM/Opus → OGG/Opus (WhatsApp), sem recodificar ────────────────────
    // Lê os pacotes Opus do WebM (EBML) e grava as páginas OGG (RFC 3533 e RFC 7845).
    var TABELA_CRC = (function () {
        var tabela = new Uint32Array(256);
        for (var i = 0; i < 256; i++) {
            var r = i << 24;
            for (var j = 0; j < 8; j++) r = (r & 0x80000000) ? ((r << 1) ^ 0x04C11DB7) : (r << 1);
            tabela[i] = r >>> 0;
        }
        return tabela;
    })();

    function lerVint(dados, pos, manterMarcador) {
        var primeiro = dados[pos];
        if (primeiro === undefined || primeiro === 0) return null;
        var tamanhoVint = 1;
        while (!(primeiro & (0x80 >> (tamanhoVint - 1)))) tamanhoVint++;
        var valor = manterMarcador ? primeiro : primeiro & (0xFF >> tamanhoVint);
        var todosUm = (primeiro & (0xFF >> tamanhoVint)) === (0xFF >> tamanhoVint);
        for (var i = 1; i < tamanhoVint; i++) {
            if (dados[pos + i] !== 0xFF) todosUm = false;
            valor = valor * 256 + dados[pos + i];
        }
        return { valor: valor, tamanho: tamanhoVint, desconhecido: !manterMarcador && todosUm };
    }

    function webmParaOgg(dados) {
        var MESTRES = { 0x18538067: 1, 0x1F43B675: 1, 0x1654AE6B: 1, 0xAE: 1, 0xA0: 1, 0xE1: 1 };
        var pacotes = [];
        var cabecalhoOpus = null;
        var canais = 1;
        var pos = 0;

        while (pos < dados.length) {
            var id = lerVint(dados, pos, true);
            if (!id) break;
            var tam = lerVint(dados, pos + id.tamanho, false);
            if (!tam) break;
            var inicio = pos + id.tamanho + tam.tamanho;
            var fim = tam.desconhecido ? dados.length : Math.min(dados.length, inicio + tam.valor);

            if (MESTRES[id.valor]) { pos = inicio; continue; }     // entra no elemento
            if (id.valor === 0x63A2) cabecalhoOpus = dados.slice(inicio, fim);   // CodecPrivate = OpusHead
            if (id.valor === 0x9F) canais = dados[inicio] || 1;                 // Channels
            if (id.valor === 0xA3 || id.valor === 0xA1) {                       // SimpleBlock / Block
                var trilha = lerVint(dados, inicio, false);
                var flags = dados[inicio + trilha.tamanho + 2];
                if (flags & 0x06) throw new Error('lacing');
                pacotes.push(dados.slice(inicio + trilha.tamanho + 3, fim));
            }
            if (tam.desconhecido) break;
            pos = fim;
        }
        if (!pacotes.length) throw new Error('vazio');

        if (!cabecalhoOpus || String.fromCharCode.apply(null, cabecalhoOpus.slice(0, 8)) !== 'OpusHead') {
            cabecalhoOpus = new Uint8Array(19);
            'OpusHead'.split('').forEach(function (letra, i) { cabecalhoOpus[i] = letra.charCodeAt(0); });
            cabecalhoOpus[8] = 1;
            cabecalhoOpus[9] = canais;
            new DataView(cabecalhoOpus.buffer).setUint16(10, 312, true);
            new DataView(cabecalhoOpus.buffer).setUint32(12, 48000, true);
        }
        var fornecedor = 'CRM Churrascaria';
        var tags = new Uint8Array(8 + 4 + fornecedor.length + 4);
        'OpusTags'.split('').forEach(function (letra, i) { tags[i] = letra.charCodeAt(0); });
        new DataView(tags.buffer).setUint32(8, fornecedor.length, true);
        fornecedor.split('').forEach(function (letra, i) { tags[12 + i] = letra.charCodeAt(0); });

        var serial = (Math.random() * 0xFFFFFFFF) >>> 0;
        var sequencia = 0;
        var paginas = [];

        function pagina(lista, granulo, tipo) {
            var segmentos = [];
            var corpoTamanho = 0;
            lista.forEach(function (pacote) {
                var resta = pacote.length;
                while (resta >= 255) { segmentos.push(255); resta -= 255; }
                segmentos.push(resta);
                corpoTamanho += pacote.length;
            });
            var bytes = new Uint8Array(27 + segmentos.length + corpoTamanho);
            var vista = new DataView(bytes.buffer);
            bytes.set([0x4F, 0x67, 0x67, 0x53], 0);  // OggS
            bytes[4] = 0;
            bytes[5] = tipo;
            vista.setUint32(6, granulo % 0x100000000, true);
            vista.setUint32(10, Math.floor(granulo / 0x100000000), true);
            vista.setUint32(14, serial, true);
            vista.setUint32(18, sequencia++, true);
            bytes[26] = segmentos.length;
            bytes.set(segmentos, 27);
            var p = 27 + segmentos.length;
            lista.forEach(function (pacote) { bytes.set(pacote, p); p += pacote.length; });
            var crc = 0;
            for (var i = 0; i < bytes.length; i++) crc = ((crc << 8) ^ TABELA_CRC[((crc >>> 24) & 0xFF) ^ bytes[i]]) >>> 0;
            vista.setUint32(22, crc, true);
            paginas.push(bytes);
        }

        function amostras(pacote) {
            var toc = pacote[0];
            var config = toc >> 3;
            var porQuadro = config < 12 ? [480, 960, 1920, 2880][config % 4]
                : (config < 16 ? [480, 960][config % 2] : [120, 240, 480, 960][config % 4]);
            var codigo = toc & 3;
            var quadros = codigo === 0 ? 1 : (codigo === 3 ? (pacote[1] & 0x3F) : 2);
            return porQuadro * quadros;
        }

        pagina([cabecalhoOpus], 0, 2);   // início do fluxo
        pagina([tags], 0, 0);
        var granulo = 0;
        var lote = [];
        var segmentosNoLote = 0;
        pacotes.forEach(function (pacote, indice) {
            var segs = Math.floor(pacote.length / 255) + 1;
            if (segmentosNoLote + segs > 255 || lote.length >= 50) {
                pagina(lote, granulo, 0);
                lote = [];
                segmentosNoLote = 0;
            }
            lote.push(pacote);
            segmentosNoLote += segs;
            granulo += amostras(pacote);
            if (indice === pacotes.length - 1) pagina(lote, granulo, 4); // fim do fluxo
        });

        return new Blob(paginas, { type: 'audio/ogg' });
    }

    // Exposto só para o teste automático da conversão.
    window.CrmMidia.webmParaOgg = webmParaOgg;
})();
