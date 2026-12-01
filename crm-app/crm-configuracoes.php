<?php
// Ajustes do CRM (só o desenvolvedor). Estado da conexão com a Meta, URL do webhook,
// automações (lembrete, parabéns, botões do lembrete, fora do horário e cron), modelos do
// WhatsApp com o mapa de variáveis, custo estimado do mês, etiquetas, respostas rápidas e o
// simulador de mensagem recebida (para testar sem a Meta). As credenciais ficam no config.php,
// fora da public_html: esta tela só mostra se estão preenchidas, nunca o valor.

require __DIR__ . '/auth.php';
require __DIR__ . '/conexao.php';
require_once __DIR__ . '/lib/Crm.php';
require_once __DIR__ . '/lib/CrmTela.php';
exigirDesenvolvedor();
garantirTabelaClientes($pdo);
crmGarantirTabelas($pdo);

$config = crmConfig();

function crmConfigAvisar(string $tipo, string $texto, string $ancora = ''): void
{
    $_SESSION['crm_aviso'] = ['tipo' => $tipo, 'texto' => $texto];
    header('Location: crm-configuracoes.php' . ($ancora !== '' ? '#' . $ancora : ''));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificarCsrf();
    $acao = (string) ($_POST['acao'] ?? '');

    // Teste de conexão e assinatura: valem para a conta do botão (1, 2...; lib/CrmContas.php).
    $indiceConta = max(1, min(CRM_CONTAS_MAX, (int) ($_POST['indice'] ?? 1)));
    crmContaAtiva($indiceConta);
    $rotuloConta = $indiceConta > 1 ? ' (conta ' . $indiceConta . ')' : '';

    if ($acao === 'testar_whatsapp') {
        if (!crmWhatsappConfigurado()) {
            crmConfigAvisar('erro', 'Preencha WA_PHONE_NUMBER_ID' . ($indiceConta > 1 ? '_' . $indiceConta : '') . ' e WA_ACCESS_TOKEN no config.php.', 'conexao');
        }
        $info = metaWaNumeroInfo();
        if (isset($info['erro'])) {
            crmConfigAvisar('erro', 'WhatsApp' . $rotuloConta . ': ' . $info['erro'], 'conexao');
        }
        $_SESSION['crm_teste_whatsapp'][$indiceConta] = [
            'numero' => (string) ($info['display_phone_number'] ?? '---'),
            'nome' => (string) ($info['verified_name'] ?? '---'),
            'qualidade' => (string) ($info['quality_rating'] ?? '---'),
            'em' => crmAgora(),
        ];
        crmConfigAvisar('ok', 'WhatsApp' . $rotuloConta . ' conectado.', 'conexao');
    }

    if ($acao === 'testar_pagina') {
        if (!crmPaginaConfigurada()) {
            crmConfigAvisar('erro', 'Preencha META_PAGE_ID' . ($indiceConta > 1 ? '_' . $indiceConta : '') . ' e META_PAGE_TOKEN' . ($indiceConta > 1 ? '_' . $indiceConta : '') . ' no config.php.', 'conexao');
        }
        $info = metaPaginaInfo();
        if (isset($info['erro'])) {
            crmConfigAvisar('erro', 'Página' . $rotuloConta . ': ' . $info['erro'], 'conexao');
        }
        $_SESSION['crm_teste_pagina'][$indiceConta] = [
            'nome' => (string) ($info['name'] ?? '---'),
            'ig_id' => (string) ($info['instagram_business_account']['id'] ?? ''),
            'ig_usuario' => (string) ($info['instagram_business_account']['username'] ?? ''),
            'em' => crmAgora(),
        ];
        crmConfigAvisar('ok', 'Página' . $rotuloConta . ' conectada.', 'conexao');
    }

    if ($acao === 'assinar_pagina') {
        $resultado = crmPaginaConfigurada() ? metaPaginaAssinarApp() : ['ok' => false, 'erro' => 'Preencha META_PAGE_ID' . ($indiceConta > 1 ? '_' . $indiceConta : '') . ' e META_PAGE_TOKEN' . ($indiceConta > 1 ? '_' . $indiceConta : '') . ' no config.php.'];
        crmConfigAvisar($resultado['ok'] ? 'ok' : 'erro', $resultado['ok'] ? 'Eventos da Página assinados: mensagens e ecos vão chegar ao webhook.' : $resultado['erro'], 'conexao');
    }

    if ($acao === 'reprocessar') {
        $ids = $pdo->query('SELECT id FROM crm_eventos WHERE processado_em IS NULL ORDER BY id LIMIT 200')->fetchAll(PDO::FETCH_COLUMN);
        $certos = 0;
        foreach ($ids as $eventoId) {
            $certos += crmProcessarEventoGuardado($pdo, (int) $eventoId) ? 1 : 0;
        }
        crmConfigAvisar($certos === count($ids) ? 'ok' : 'erro', $certos . ' de ' . count($ids) . ' evento(s) processado(s).', 'conexao');
    }

    if ($acao === 'sincronizar_modelos') {
        $resultado = crmSincronizarTemplates($pdo);
        crmConfigAvisar($resultado['ok'] ? 'ok' : 'erro', $resultado['ok'] ? $resultado['total'] . ' modelo(s) sincronizado(s).' : $resultado['erro'], 'modelos');
    }

    if ($acao === 'criar_etiqueta') {
        $nome = crmLimparTexto((string) ($_POST['nome'] ?? ''), 40);
        $cor = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($_POST['cor'] ?? '')) ? $_POST['cor'] : '#8b2e2e';
        if ($nome === '') {
            crmConfigAvisar('erro', 'Informe o nome da etiqueta.', 'etiquetas');
        }
        $pdo->prepare('INSERT INTO crm_etiquetas (nome, cor) VALUES (?, ?) ON DUPLICATE KEY UPDATE cor = VALUES(cor)')->execute([$nome, $cor]);
        crmConfigAvisar('ok', 'Etiqueta salva.', 'etiquetas');
    }

    if ($acao === 'excluir_etiqueta') {
        $pdo->prepare('DELETE FROM crm_etiquetas WHERE id = ?')->execute([(int) ($_POST['id'] ?? 0)]);
        crmConfigAvisar('ok', 'Etiqueta excluída (saiu também das conversas).', 'etiquetas');
    }

    if ($acao === 'salvar_resposta') {
        $atalho = strtolower(preg_replace('/[^A-Za-z0-9_-]+/', '', (string) ($_POST['atalho'] ?? '')) ?? '');
        $texto = crmLimparTexto((string) ($_POST['texto'] ?? ''), 2000);
        if ($atalho === '' || $texto === '') {
            crmConfigAvisar('erro', 'Informe o atalho (letras, números, - ou _) e o texto.', 'respostas');
        }
        $pdo->prepare('INSERT INTO crm_respostas_rapidas (atalho, texto, criado_em) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE texto = VALUES(texto)')
            ->execute([mb_substr($atalho, 0, 30), $texto, crmAgora()]);
        crmConfigAvisar('ok', 'Resposta rápida "/' . $atalho . '" salva.', 'respostas');
    }

    if ($acao === 'excluir_resposta') {
        $pdo->prepare('DELETE FROM crm_respostas_rapidas WHERE id = ?')->execute([(int) ($_POST['id'] ?? 0)]);
        crmConfigAvisar('ok', 'Resposta rápida excluída.', 'respostas');
    }

    if ($acao === 'simular') {
        $canal = array_key_exists($_POST['canal'] ?? '', CRM_CANAIS) ? $_POST['canal'] : 'whatsapp';
        // Conta que recebe (com duas contas no canal): o id dela vai no evento, como a Meta faria.
        $contaSimulada = '';
        foreach (crmContasDoCanal($canal) as $item) {
            if ($item['indice'] === (int) ($_POST['conta_indice'] ?? 1)) {
                $contaSimulada = $item['conta'];
            }
        }
        $idRecebido = crmIdRecebimento($canal, $contaSimulada);
        $texto = crmLimparTexto((string) ($_POST['texto'] ?? ''), 4096);
        $nome = crmLimparTexto((string) ($_POST['nome'] ?? ''), 200);
        $agora = time();
        $idMensagem = 'simulado.' . bin2hex(random_bytes(10));

        // Arquivo opcional: simula foto, figurinha, áudio, vídeo ou documento recebido (a cópia fica na
        // pasta crm-midia, como se já tivesse sido baixada da Meta).
        $arquivoSimulado = null;
        $mimeSimulado = null;
        $tipoSimulado = null;
        if (isset($_FILES['arquivo']) && (int) $_FILES['arquivo']['error'] !== UPLOAD_ERR_NO_FILE) {
            if ((int) $_FILES['arquivo']['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($_FILES['arquivo']['tmp_name'])) {
                crmConfigAvisar('erro', 'Não foi possível receber o arquivo (grande demais?).', 'simulador');
            }
            $arquivoSimulado = (string) file_get_contents($_FILES['arquivo']['tmp_name']);
            $mimeSimulado = crmMidiaMime($arquivoSimulado);
            if ($mimeSimulado === null) {
                crmConfigAvisar('erro', 'Tipo de arquivo não aceito no simulador.', 'simulador');
            }
            $tipoSimulado = !empty($_POST['figurinha']) && str_starts_with($mimeSimulado, 'image/') ? 'sticker' : crmMidiaTipoPorMime($mimeSimulado);
        }

        if ($texto === '' && $arquivoSimulado === null) {
            crmConfigAvisar('erro', 'Escreva a mensagem simulada ou escolha um arquivo.', 'simulador');
        }

        // Reação do cliente (o texto é o emoji) à última mensagem da conversa deste contato.
        if (!empty($_POST['reacao'])) {
            if (crmEmojiValido($texto) === null) {
                crmConfigAvisar('erro', 'Para simular uma reação, escreva só o emoji na mensagem (ex.: 👍).', 'simulador');
            }
            $contato = $canal === 'whatsapp' ? crmTelefoneParaWhatsapp((string) ($_POST['contato'] ?? '')) : crmSoDigitos((string) ($_POST['contato'] ?? ''));
            $conversaReacao = $canal === 'whatsapp' ? crmConversaPorTelefone($pdo, $contato, $contaSimulada) : null;
            if ($conversaReacao === null && $contato !== '') {
                $stmt = $pdo->prepare('SELECT * FROM crm_conversas WHERE canal = ? AND conta = ? AND contato_externo = ?');
                $stmt->execute([$canal, $contaSimulada, $contato]);
                $conversaReacao = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            if ($conversaReacao === null || $conversaReacao['canal'] !== $canal) {
                crmConfigAvisar('erro', 'Não há conversa deste contato neste canal para reagir.', 'simulador');
            }
            $stmt = $pdo->prepare("SELECT id, meta_id FROM crm_mensagens WHERE conversa_id = ? AND tipo NOT IN ('nota', 'sistema') ORDER BY id DESC LIMIT 1");
            $stmt->execute([$conversaReacao['id']]);
            $alvo = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$alvo) {
                crmConfigAvisar('erro', 'A conversa ainda não tem mensagem para reagir.', 'simulador');
            }
            $alvoMetaId = (string) $alvo['meta_id'];
            if ($alvoMetaId === '') {
                // Mensagem enviada no modo de teste não tem id da Meta: ganha um de mentira para a reação achar.
                $alvoMetaId = 'simulado.' . bin2hex(random_bytes(10));
                $pdo->prepare('UPDATE crm_mensagens SET meta_id = ?, meta_id_hash = ? WHERE id = ?')
                    ->execute([$alvoMetaId, crmHashMetaId($canal, $alvoMetaId), $alvo['id']]);
            }
            if ($canal === 'whatsapp') {
                $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => $config['wa_waba_id'] ?: '0', 'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['phone_number_id' => $idRecebido],
                        'contacts' => [['wa_id' => $conversaReacao['contato_externo'], 'profile' => ['name' => $nome]]],
                        'messages' => [['id' => $idMensagem, 'from' => $conversaReacao['contato_externo'], 'timestamp' => (string) $agora,
                            'type' => 'reaction', 'reaction' => ['message_id' => $alvoMetaId, 'emoji' => $texto]]],
                    ],
                ]]]]];
            } else {
                $entrada = $idRecebido;
                $payload = ['object' => $canal === 'messenger' ? 'page' : 'instagram', 'entry' => [['id' => $entrada, 'time' => $agora * 1000, 'messaging' => [[
                    'sender' => ['id' => $conversaReacao['contato_externo']],
                    'recipient' => ['id' => $entrada],
                    'timestamp' => $agora * 1000,
                    'reaction' => ['mid' => $alvoMetaId, 'action' => 'react', 'reaction' => 'other', 'emoji' => $texto],
                ]]]]];
            }
            crmProcessarPayload($pdo, $payload);
            $_SESSION['crm_aviso'] = ['tipo' => 'ok', 'texto' => 'Reação simulada: ' . $texto];
            header('Location: crm.php?c=' . (int) $conversaReacao['id']);
            exit;
        }

        if ($canal === 'whatsapp') {
            $de = crmTelefoneParaWhatsapp((string) ($_POST['contato'] ?? ''));
            if ($de === '') {
                crmConfigAvisar('erro', 'Informe um telefone válido, com DDD.', 'simulador');
            }
            $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => $config['wa_waba_id'] ?: '0', 'changes' => [[
                'field' => 'messages',
                'value' => [
                    'messaging_product' => 'whatsapp',
                    'metadata' => ['phone_number_id' => $idRecebido],
                    'contacts' => [['wa_id' => $de, 'profile' => ['name' => $nome]]],
                    'messages' => [$arquivoSimulado !== null
                        ? ['id' => $idMensagem, 'from' => $de, 'timestamp' => (string) $agora, 'type' => $tipoSimulado,
                            $tipoSimulado => ['id' => 'simulado', 'mime_type' => $mimeSimulado, 'caption' => $texto, 'filename' => (string) ($_FILES['arquivo']['name'] ?? '')]]
                        : ['id' => $idMensagem, 'from' => $de, 'timestamp' => (string) $agora, 'type' => 'text', 'text' => ['body' => $texto]]],
                ],
            ]]]]];
        } else {
            $pessoa = crmSoDigitos((string) ($_POST['contato'] ?? ''));
            if (strlen($pessoa) < 5) {
                $pessoa = (string) random_int(1000000000000, 9999999999999);
            }
            $entrada = $idRecebido;
            $payload = ['object' => $canal === 'messenger' ? 'page' : 'instagram', 'entry' => [['id' => $entrada, 'time' => $agora * 1000, 'messaging' => [[
                'sender' => ['id' => $pessoa],
                'recipient' => ['id' => $entrada],
                'timestamp' => $agora * 1000,
                'message' => ['mid' => $idMensagem] + ($texto !== '' ? ['text' => $texto] : []) + ($arquivoSimulado !== null ? ['attachments' => [[
                    'type' => $tipoSimulado === 'document' ? 'file' : ($tipoSimulado === 'sticker' ? 'image' : $tipoSimulado),
                    'payload' => ['url' => 'https://scontent.xx.fbcdn.net/simulado'] + ($tipoSimulado === 'sticker' ? ['sticker_id' => 369239263222822] : []),
                ]]] : []),
            ]]]]];
        }

        crmProcessarPayload($pdo, $payload);
        $stmt = $pdo->prepare('SELECT conversa_id FROM crm_mensagens WHERE meta_id_hash = ?');
        $stmt->execute([crmHashMetaId($canal, $idMensagem)]);
        $conversaId = (int) $stmt->fetchColumn();

        if ($arquivoSimulado !== null && $conversaId > 0 && crmMidiaGarantirPasta(crmMidiaPasta())) {
            $stmt = $pdo->prepare("SELECT id FROM crm_mensagens WHERE conversa_id = ? AND tipo = 'midia' ORDER BY id DESC LIMIT 1");
            $stmt->execute([$conversaId]);
            $mensagemMidia = (int) $stmt->fetchColumn();
            if ($mensagemMidia > 0) {
                file_put_contents(crmMidiaArquivoCache($mensagemMidia), $arquivoSimulado);
            }
        }

        if ($conversaId > 0 && $nome !== '' && $canal !== 'whatsapp') {
            $pdo->prepare("UPDATE crm_conversas SET nome_contato = ? WHERE id = ? AND nome_contato = ''")->execute([$nome, $conversaId]);
        }

        $_SESSION['crm_aviso'] = ['tipo' => 'ok', 'texto' => 'Mensagem simulada recebida.'];
        header('Location: crm.php' . ($conversaId > 0 ? '?c=' . $conversaId : ''));
        exit;
    }

    if ($acao === 'apagar_simuladas') {
        $apagadas = $pdo->exec(
            "DELETE FROM crm_conversas WHERE id IN (SELECT conversa_id FROM (
                SELECT conversa_id FROM crm_mensagens GROUP BY conversa_id
                HAVING SUM(meta_id LIKE 'simulado.%' OR status = 'simulada') > 0
                   AND SUM(meta_id IS NOT NULL AND meta_id NOT LIKE 'simulado.%') = 0
             ) AS simuladas)"
        );
        crmConfigAvisar('ok', (int) $apagadas . ' conversa(s) de teste apagada(s).', 'simulador');
    }

    if ($acao === 'salvar_automacoes') {
        $valores = [];
        foreach (['lembrete', 'aniversario', 'confirmacao', 'retomar', 'pesquisa', 'retorno'] as $finalidade) {
            $id = (int) ($_POST['modelo_' . $finalidade] ?? 0);
            $template = $id > 0 ? crmBuscarTemplate($pdo, $id) : null;
            $valores['modelo_' . $finalidade] = $template !== null ? (string) $template['id'] : '';
        }
        foreach (['auto_lembrete', 'auto_aniversario', 'auto_pesquisa', 'funil_aviso', 'auto_confirmar_botao', 'auto_cancelar_botao', 'ausencia_ativa'] as $chave) {
            $valores[$chave] = !empty($_POST[$chave]) ? '1' : '0';
        }
        $valores['auto_lembrete_hora'] = crmHoraValida((string) ($_POST['auto_lembrete_hora'] ?? '')) ?? '10:00';
        $valores['auto_aniversario_hora'] = crmHoraValida((string) ($_POST['auto_aniversario_hora'] ?? '')) ?? '09:00';
        $valores['auto_pesquisa_hora'] = crmHoraValida((string) ($_POST['auto_pesquisa_hora'] ?? '')) ?? '11:00';
        $valores['funil_aviso_hora'] = crmHoraValida((string) ($_POST['funil_aviso_hora'] ?? '')) ?? '09:00';
        $valores['auto_lembrete_dias'] = (string) max(0, min(3, (int) ($_POST['auto_lembrete_dias'] ?? 1)));
        $valores['retorno_dias'] = (string) max(7, min(3650, (int) ($_POST['retorno_dias'] ?? 90)));
        $gerenteAlerta = (int) ($_POST['pesquisa_alerta_funcionario'] ?? 0);
        $valores['pesquisa_alerta_funcionario'] = $gerenteAlerta > 0 ? (string) $gerenteAlerta : '';
        foreach (['pesquisa_link_pampulha', 'pesquisa_link_casarao'] as $chaveLink) {
            $link = trim((string) ($_POST[$chaveLink] ?? ''));
            if ($link !== '' && !preg_match('#^https?://#i', $link)) {
                crmConfigAvisar('erro', 'O link de avaliação do Google deve começar com https://', 'automacoes');
            }
            $valores[$chaveLink] = mb_substr($link, 0, 500);
        }
        foreach (['texto_confirmado', 'texto_cancelamento', 'texto_reserva_criada', 'ausencia_texto', 'pesquisa_texto_alta', 'pesquisa_texto_sem_link', 'pesquisa_texto_baixa'] as $chave) {
            $texto = crmLimparTexto((string) ($_POST[$chave] ?? ''), 1000);
            $valores[$chave] = $texto !== '' ? $texto : CRM_AJUSTES_PADRAO[$chave];
        }
        $horarios = [];
        for ($dia = 0; $dia < 7; $dia++) {
            $horarios[$dia] = [
                'aberto' => !empty($_POST['aberto'][$dia]),
                'de' => crmHoraValida((string) ($_POST['de'][$dia] ?? '')) ?? '11:00',
                'ate' => crmHoraValida((string) ($_POST['ate'][$dia] ?? '')) ?? '23:00',
            ];
        }
        $valores['horarios'] = json_encode($horarios);

        if ($valores['auto_lembrete'] === '1' && $valores['modelo_lembrete'] === '') {
            crmConfigAvisar('erro', 'Para ligar o lembrete automático, escolha o modelo de lembrete.', 'automacoes');
        }
        if ($valores['auto_aniversario'] === '1' && $valores['modelo_aniversario'] === '') {
            crmConfigAvisar('erro', 'Para ligar o parabéns automático, escolha o modelo de aniversário.', 'automacoes');
        }
        if ($valores['auto_pesquisa'] === '1' && $valores['modelo_pesquisa'] === '') {
            crmConfigAvisar('erro', 'Para ligar a pesquisa de satisfação automática, escolha o modelo de pesquisa.', 'automacoes');
        }

        crmSalvarAjustes($pdo, $valores);
        Logger::audit('crm_automacoes_salvas', [
            'auto_lembrete' => $valores['auto_lembrete'],
            'auto_aniversario' => $valores['auto_aniversario'],
            'auto_pesquisa' => $valores['auto_pesquisa'],
            'ausencia_ativa' => $valores['ausencia_ativa'],
            'auto_confirmar_botao' => $valores['auto_confirmar_botao'],
            'auto_cancelar_botao' => $valores['auto_cancelar_botao'],
        ]);
        crmConfigAvisar('ok', 'Automações salvas.', 'automacoes');
    }

    if ($acao === 'salvar_menu') {
        $menuAuto = !empty($_POST['menu_auto']) ? '1' : '0';
        $menuTexto = crmLimparTexto((string) ($_POST['menu_texto'] ?? ''), 1024);
        if ($menuTexto === '') {
            $menuTexto = CRM_AJUSTES_PADRAO['menu_texto'];
        }
        $opcoesPost = (array) ($_POST['menu_op'] ?? []);
        $opcoes = [];
        $usadas = [];
        foreach ($opcoesPost as $item) {
            if (!is_array($item)) {
                continue;
            }
            $titulo = trim(mb_substr(crmLimparTexto((string) ($item['titulo'] ?? ''), 40), 0, 24));
            if ($titulo === '') {
                continue;
            }
            $chave = strtolower(preg_replace('/[^a-z0-9_]+/i', '_', (string) ($item['chave'] ?? '')) ?? '');
            $chave = trim($chave, '_');
            if ($chave === '' || isset($usadas[$chave])) {
                $chave = 'op_' . (count($opcoes) + 1);
            }
            $usadas[$chave] = true;
            $opcoes[] = [
                'chave' => mb_substr($chave, 0, 24),
                'titulo' => $titulo,
                'descricao' => trim(mb_substr(crmLimparTexto((string) ($item['descricao'] ?? ''), 100), 0, 72)),
                'resposta' => crmLimparTexto((string) ($item['resposta'] ?? ''), 1500),
                'chamar_equipe' => !empty($item['chamar_equipe']),
            ];
            if (count($opcoes) >= 10) {
                break;
            }
        }
        if ($opcoes === []) {
            crmConfigAvisar('erro', 'Informe pelo menos uma opção no menu.', 'menu');
        }
        crmSalvarAjustes($pdo, [
            'menu_auto' => $menuAuto,
            'menu_texto' => $menuTexto,
            'menu_opcoes' => json_encode($opcoes, JSON_UNESCAPED_UNICODE),
        ]);
        Logger::audit('crm_menu_salvo', ['menu_auto' => $menuAuto, 'opcoes' => count($opcoes)]);
        crmConfigAvisar('ok', 'Menu com botões salvo.', 'menu');
    }

    if ($acao === 'restaurar_menu') {
        crmSalvarAjustes($pdo, ['menu_opcoes' => '', 'menu_texto' => CRM_AJUSTES_PADRAO['menu_texto']]);
        crmConfigAvisar('ok', 'Opções padrão do menu restauradas.', 'menu');
    }

    if ($acao === 'salvar_ia') {
        $iaAtiva = !empty($_POST['ia_ativa']) ? '1' : '0';
        if ($iaAtiva === '1' && !crmIaConfigurada()) {
            crmConfigAvisar('erro', 'Preencha ANTHROPIC_API_KEY no config.php antes de ligar a IA.', 'ia');
        }
        $limiteDia = max(1, min(2000, (int) ($_POST['ia_limite_dia'] ?? 100)));
        $informacoes = crmLimparTexto((string) ($_POST['ia_informacoes'] ?? ''), 8000);
        crmSalvarAjustes($pdo, [
            'ia_ativa' => $iaAtiva,
            'ia_limite_dia' => (string) $limiteDia,
            'ia_informacoes' => $informacoes,
        ]);
        Logger::audit('crm_ia_salva', ['ia_ativa' => $iaAtiva, 'limite_dia' => $limiteDia]);
        crmConfigAvisar('ok', 'Configurações de IA salvas.', 'ia');
    }

    if ($acao === 'rodar_automacoes') {
        @set_time_limit(90);
        $linhas = crmRodarAutomacoes($pdo, 40.0);
        crmConfigAvisar('ok', 'Automações: ' . implode(' ', $linhas), 'automacoes');
    }

    if ($acao === 'salvar_mapa') {
        $template = crmBuscarTemplate($pdo, (int) ($_POST['template_id'] ?? 0));
        if ($template === null) {
            crmConfigAvisar('erro', 'Modelo não encontrado.', 'modelos');
        }
        $mapa = [];
        for ($i = 0; $i < (int) $template['variaveis']; $i++) {
            $fonteVariavel = (string) ($_POST['mapa'][$i]['fonte'] ?? '');
            $mapa[] = [
                'fonte' => array_key_exists($fonteVariavel, CRM_FONTES_VARIAVEL) ? $fonteVariavel : '',
                'texto' => crmVariavelTemplate((string) ($_POST['mapa'][$i]['texto'] ?? '')),
            ];
        }
        $pdo->prepare('UPDATE crm_templates SET mapa_variaveis = ? WHERE id = ?')->execute([json_encode($mapa, JSON_UNESCAPED_UNICODE), $template['id']]);
        crmConfigAvisar('ok', 'Variáveis do modelo "' . $template['nome'] . '" salvas.', 'modelo-' . (int) $template['id']);
    }

    if ($acao === 'criar_exemplos') {
        if (crmWhatsappConfigurado()) {
            crmConfigAvisar('erro', 'Com o WhatsApp conectado, use os modelos reais (Sincronizar modelos).', 'modelos');
        }
        $criados = crmCriarModelosExemplo($pdo);
        crmConfigAvisar('ok', $criados . ' modelo(s) de exemplo criado(s) e escolhido(s) nas automações. Eles somem ao sincronizar com a Meta.', 'modelos');
    }

    if ($acao === 'sugerir_respostas') {
        $criadas = crmAdicionarSugestoes($pdo, false, ['respostas'])['respostas'];
        crmConfigAvisar('ok', $criadas . ' resposta(s) sugerida(s) adicionada(s). As que já existiam com o mesmo atalho ficaram como estavam.', 'respostas');
    }

    if ($acao === 'sugerir_etiquetas') {
        $criadas = crmAdicionarSugestoes($pdo, false, ['etiquetas'])['etiquetas'];
        crmConfigAvisar('ok', $criadas . ' etiqueta(s) sugerida(s) adicionada(s). As que já existiam com o mesmo nome ficaram como estavam.', 'etiquetas');
    }

    crmConfigAvisar('erro', 'Ação desconhecida.');
}

$aviso = $_SESSION['crm_aviso'] ?? null;
unset($_SESSION['crm_aviso']);
// Resultado do último teste, por conta (o formato antigo, sem conta, vale como conta 1).
$testesWhatsapp = $_SESSION['crm_teste_whatsapp'] ?? [];
$testesWhatsapp = isset($testesWhatsapp['em']) ? [1 => $testesWhatsapp] : (array) $testesWhatsapp;
$testesPagina = $_SESSION['crm_teste_pagina'] ?? [];
$testesPagina = isset($testesPagina['em']) ? [1 => $testesPagina] : (array) $testesPagina;

$esquema = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
$caminhoBase = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$urlWebhook = $esquema . '://' . ($_SERVER['HTTP_HOST'] ?? 'SEU-DOMINIO') . $caminhoBase . '/webhook-meta.php';
$webhookLocal = $esquema !== 'https' || preg_match('/^(localhost|127\.|\[::1\])/', (string) ($_SERVER['HTTP_HOST'] ?? ''));

$ultimoEvento = $pdo->query('SELECT MAX(recebido_em) FROM crm_eventos')->fetchColumn() ?: null;
$eventosPendentes = (int) $pdo->query('SELECT COUNT(*) FROM crm_eventos WHERE processado_em IS NULL')->fetchColumn();
$modelos = $pdo->query('SELECT * FROM crm_templates ORDER BY status, nome, idioma')->fetchAll(PDO::FETCH_ASSOC);
$etiquetas = $pdo->query('SELECT e.*, (SELECT COUNT(*) FROM crm_conversa_etiquetas ce WHERE ce.etiqueta_id = e.id) AS usos FROM crm_etiquetas e ORDER BY nome')->fetchAll(PDO::FETCH_ASSOC);
$respostas = $pdo->query('SELECT * FROM crm_respostas_rapidas ORDER BY atalho')->fetchAll(PDO::FETCH_ASSOC);
$ajustes = crmAjustes($pdo);
$horarios = crmHorarios($pdo);
$menuOpcoes = crmMenuOpcoes($pdo);
$equipeAtiva = $pdo->query('SELECT id, nome FROM funcionarios WHERE ativo = 1 ORDER BY nome')->fetchAll(PDO::FETCH_ASSOC);
$iaUsosHoje = crmIaUsosHoje($pdo);
$iaResumoMes = crmIaResumoMes($pdo, crmAgoraDt()->format('Y-m'));
$aprovados = array_values(array_filter($modelos, fn ($modelo) => $modelo['status'] === 'APPROVED' && $modelo['suportado']));
$caminhoCron = str_replace('\\', '/', __DIR__) . '/crm-cron.php';
$abertoAgora = crmAbertoEm($horarios, new DateTime('now', new DateTimeZone(CRM_FUSO)));

$fuso = new DateTimeZone(CRM_FUSO);
$mesesOpcoes = [];
for ($i = 0; $i < 12; $i++) {
    $data = (new DateTime('first day of this month', $fuso))->modify('-' . $i . ' months');
    $mesesOpcoes[$data->format('Y-m')] = $data->format('m/Y');
}
$mesCusto = array_key_exists($_GET['mes'] ?? '', $mesesOpcoes) ? $_GET['mes'] : array_key_first($mesesOpcoes);
$custo = crmCustoMes($pdo, $mesCusto);

$checagens = [
    ['META_APP_SECRET (assinatura do webhook)', $config['app_secret'] !== '', crmMascarar($config['app_secret'])],
    ['META_VERIFY_TOKEN (verificação do webhook)', $config['verify_token'] !== '', crmMascarar($config['verify_token'])],
];
// Conta 1 sempre; as outras (WA_PHONE_NUMBER_ID_2...) só quando algum campo delas está preenchido.
$contasConfig = $config['contas'];
foreach ($contasConfig as $indiceConta => $contaConfig) {
    $sufixo = $indiceConta > 1 ? '_' . $indiceConta : '';
    $usada = $indiceConta === 1 || $contaConfig['wa_phone_number_id'] !== '' || $contaConfig['page_id'] !== '' || $contaConfig['ig_id'] !== '';
    if (!$usada) {
        continue;
    }
    $daConta = $indiceConta > 1 ? ', conta ' . $indiceConta : '';
    $herdado = $indiceConta > 1 ? ' (vazio = o mesmo da conta 1)' : '';
    $checagens[] = ['WA_PHONE_NUMBER_ID' . $sufixo . ' (número do WhatsApp' . $daConta . ')', $contaConfig['wa_phone_number_id'] !== '', $contaConfig['wa_phone_number_id']];
    if ($indiceConta === 1 || $contaConfig['wa_phone_number_id'] !== '') {
        $checagens[] = ['WA_WABA_ID' . $sufixo . ' (conta do WhatsApp, para os modelos' . $daConta . ')' . $herdado, $contaConfig['wa_waba_id'] !== '', $contaConfig['wa_waba_id']];
        $checagens[] = ['WA_ACCESS_TOKEN' . $sufixo . ' (token do WhatsApp' . $daConta . ')' . $herdado, $contaConfig['wa_token'] !== '', crmMascarar($contaConfig['wa_token'])];
    }
    $checagens[] = ['META_PAGE_ID' . $sufixo . ' (Página do Facebook' . $daConta . ')', $contaConfig['page_id'] !== '', $contaConfig['page_id']];
    $checagens[] = ['META_PAGE_TOKEN' . $sufixo . ' (token da Página' . $daConta . ')', $contaConfig['page_token'] !== '', crmMascarar($contaConfig['page_token'])];
    $checagens[] = ['META_IG_ID' . $sufixo . ' (Instagram profissional' . $daConta . ')', $contaConfig['ig_id'] !== '', $contaConfig['ig_id']];
}
// Conta 2 só de Instagram precisa da Página 2 (o Instagram responde pelo token da Página ligada a ele).
$avisoContas = [];
foreach ($contasConfig as $indiceConta => $contaConfig) {
    if ($indiceConta > 1 && $contaConfig['ig_id'] !== '' && ($contaConfig['page_id'] === '' || $contaConfig['page_token'] === '')) {
        $avisoContas[] = 'O Instagram da conta ' . $indiceConta . ' precisa da Página ligada a ele: preencha META_PAGE_ID_' . $indiceConta . ' e META_PAGE_TOKEN_' . $indiceConta . '.';
    }
}

function crmDinheiro(float $valor): string
{
    return 'R$ ' . number_format($valor, 2, ',', '.');
}

$avisosTecnicos = crmVerAvisosTecnicos();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ajustes do CRM - Churrascaria Pampulha</title>
    <link rel="stylesheet" href="style.css?v=<?= e(CRM_APP_VERSAO) ?>">
    <?php include __DIR__ . '/pwa-head.php'; ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <?php include __DIR__ . '/menu-crm.php'; ?>

    <section class="painel-reservas<?= temaCasaraoAtivo() ? ' painel-reservas--casarao' : '' ?>">
        <div class="container crm-config">
            <div class="crm-topo">
                <?= crmTelaNavegacao('crm-configuracoes.php') ?>
            </div>
            <div class="panel-header">
                <div class="panel-header-icon"><i class="fa-solid fa-gear"></i></div>
                <div>
                    <h2>Ajustes do CRM<?php if ($avisosTecnicos): ?> <span class="badge badge-info">Desenvolvedor</span><?php endif; ?></h2>
                    <p>Conexão com a Meta, automações, modelos, custo, etiquetas, respostas rápidas e simulador.</p>
                </div>
            </div>
            <?php // Abas: o script no fim da página mostra uma seção por vez (pelo #endereço). Sem JavaScript, aparece tudo. ?>
            <nav class="crm-sumario crm-sumario--abas" aria-label="Seções dos ajustes" id="crm-ajustes-abas">
                <?php foreach ([
                    'conexao' => ['fa-plug', 'Conexão'], 'automacoes' => ['fa-robot', 'Automações'], 'menu' => ['fa-list-ul', 'Menu com botões'], 'ia' => ['fa-wand-magic-sparkles', 'IA'],
                    'avisos' => ['fa-bell', 'Avisos'], 'modelos' => ['fa-file-lines', 'Modelos'],
                    'custo' => ['fa-sack-dollar', 'Custo'], 'etiquetas' => ['fa-tags', 'Etiquetas'], 'respostas' => ['fa-bolt', 'Respostas rápidas'],
                    'simulador' => ['fa-flask', 'Simulador'],
                ] as $ancoraAba => [$iconeAba, $rotuloAba]): ?>
                    <a href="#<?= e($ancoraAba) ?>" data-aba-ajuste="<?= e($ancoraAba) ?>"><i class="fa-solid <?= e($iconeAba) ?>" aria-hidden="true"></i> <?= e($rotuloAba) ?></a>
                <?php endforeach; ?>
            </nav>

            <?php if ($aviso !== null): ?>
                <p class="crm-faixa crm-faixa--<?= $aviso['tipo'] === 'ok' ? 'ok' : 'erro' ?>" role="status"><i class="fa-solid <?= $aviso['tipo'] === 'ok' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i> <?= e($aviso['texto']) ?></p>
            <?php endif; ?>

            <div class="reserva-form-card" id="conexao">
                <div class="card-header-bar"><i class="fa-solid fa-plug"></i><h3>Conexão com a Meta</h3></div>
                <?php if ($avisosTecnicos && !crmWhatsappConfigurado() && !crmPaginaConfigurada()): ?>
                    <p class="crm-faixa crm-faixa--aviso"><i class="fa-solid fa-flask"></i> <strong>Modo de teste:</strong> nenhuma credencial preenchida. O CRM funciona, mas nada sai para a Meta (os envios ficam como "simulada"). O passo a passo para conectar está no README, seção "CRM".</p>
                <?php endif; ?>
                <p class="crm-ajuda">As credenciais ficam no <code>config.php</code> (fora da <code>public_html</code>), nunca no banco nem nesta tela. Aqui aparece só se estão preenchidas e o fim de cada segredo.</p>
                <div class="crm-tabela-rolagem"><table class="crm-tabela">
                    <thead><tr><th>Item do config.php</th><th>Situação</th><th>Valor</th></tr></thead>
                    <tbody>
                        <?php foreach ($checagens as [$rotulo, $ok, $valor]): ?>
                            <tr>
                                <td><?= e($rotulo) ?></td>
                                <td><?= $ok ? '<span class="crm-selo crm-selo--verde"><i class="fa-solid fa-circle-check"></i> Preenchido</span>' : '<span class="crm-selo crm-selo--ambar"><i class="fa-solid fa-circle-minus"></i> Falta</span>' ?></td>
                                <td><code><?= e($ok ? $valor : '---') ?></code></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>

                <?php foreach ($avisoContas as $textoAviso): ?>
                    <p class="crm-faixa crm-faixa--aviso"><i class="fa-solid fa-triangle-exclamation"></i> <?= e($textoAviso) ?></p>
                <?php endforeach; ?>
                <p class="crm-ajuda"><strong>Duas contas no mesmo canal</strong> (dois WhatsApp, duas Páginas, dois Instagram): repita as variáveis no <code>config.php</code> com <code>_2</code> no fim (<code>WA_PHONE_NUMBER_ID_2</code>, <code>META_PAGE_ID_2</code>, <code>META_PAGE_TOKEN_2</code>, <code>META_IG_ID_2</code>...) e, se quiser, dê nomes com <code>WA_NOME</code>/<code>WA_NOME_2</code>, <code>META_PAGE_NOME</code>/<code>META_PAGE_NOME_2</code> e <code>META_IG_NOME</code>/<code>META_IG_NOME_2</code>. O webhook é o mesmo; cada conversa responde pela conta que recebeu. Passo a passo no README.</p>

                <div class="crm-config-grade">
                    <?php foreach ($contasConfig as $indiceConta => $contaConfig): ?>
                        <?php
                        $mostrarWa = $indiceConta === 1 || $contaConfig['wa_phone_number_id'] !== '';
                        $mostrarPagina = $indiceConta === 1 || $contaConfig['page_id'] !== '' || $contaConfig['ig_id'] !== '';
                        $tituloConta = $indiceConta > 1 ? ' (conta ' . $indiceConta . ')' : (crmTemVariasContas() ? ' (conta 1)' : '');
                        $testeWhatsapp = $testesWhatsapp[$indiceConta] ?? null;
                        $testePagina = $testesPagina[$indiceConta] ?? null;
                        $sufixoIg = $indiceConta > 1 ? '_' . $indiceConta : '';
                        ?>
                        <?php if ($mostrarWa): ?>
                            <div>
                                <h4><i class="fa-brands fa-whatsapp"></i> WhatsApp<?= e($tituloConta) ?></h4>
                                <?php if ($testeWhatsapp !== null): ?>
                                    <p class="crm-ajuda">Último teste (<?= e(crmFormatarDataHora($testeWhatsapp['em'])) ?>): <strong><?= e($testeWhatsapp['nome']) ?></strong> · <?= e($testeWhatsapp['numero']) ?> · qualidade <?= e($testeWhatsapp['qualidade']) ?></p>
                                <?php endif; ?>
                                <form method="POST" action="crm-configuracoes.php">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                    <input type="hidden" name="acao" value="testar_whatsapp">
                                    <input type="hidden" name="indice" value="<?= (int) $indiceConta ?>">
                                    <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-vial"></i>Testar conexão</button>
                                </form>
                            </div>
                        <?php endif; ?>
                        <?php if ($mostrarPagina): ?>
                            <div>
                                <h4><i class="fa-brands fa-facebook-messenger"></i> Messenger e <i class="fa-brands fa-instagram"></i> Instagram<?= e($tituloConta) ?></h4>
                                <?php if ($testePagina !== null): ?>
                                    <p class="crm-ajuda">Último teste (<?= e(crmFormatarDataHora($testePagina['em'])) ?>): Página <strong><?= e($testePagina['nome']) ?></strong>
                                        <?= $testePagina['ig_id'] !== '' ? ' · Instagram @' . e($testePagina['ig_usuario']) . ' (ID ' . e($testePagina['ig_id']) . ', coloque em META_IG_ID' . e($sufixoIg) . ')' : ' · nenhum Instagram profissional ligado à Página' ?></p>
                                <?php endif; ?>
                                <div class="crm-botoes">
                                    <form method="POST" action="crm-configuracoes.php">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="acao" value="testar_pagina">
                                        <input type="hidden" name="indice" value="<?= (int) $indiceConta ?>">
                                        <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-vial"></i>Testar conexão</button>
                                    </form>
                                    <form method="POST" action="crm-configuracoes.php">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="acao" value="assinar_pagina">
                                        <input type="hidden" name="indice" value="<?= (int) $indiceConta ?>">
                                        <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-bell"></i>Assinar eventos da Página</button>
                                    </form>
                                </div>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>

                <h4><i class="fa-solid fa-link"></i> Webhook</h4>
                <p class="crm-ajuda">Cadastre esta URL no app da Meta (WhatsApp → Configuração e Messenger/Instagram → Webhooks), com o mesmo token de verificação do <code>META_VERIFY_TOKEN</code>. Campos a assinar: <code>messages</code> (WhatsApp) e <code>messages</code> + <code>message_echoes</code> (Página e Instagram).</p>
                <div class="crm-copiar">
                    <input type="text" readonly value="<?= e($urlWebhook) ?>" id="crm-url-webhook" aria-label="URL do webhook">
                    <button type="button" class="btn btn-outline btn-sm" onclick="navigator.clipboard.writeText(document.getElementById('crm-url-webhook').value); this.textContent = 'Copiado';">Copiar</button>
                </div>
                <?php if ($webhookLocal): ?>
                    <p class="crm-faixa crm-faixa--aviso"><i class="fa-solid fa-triangle-exclamation"></i> Este endereço é local ou sem HTTPS: a Meta só chama endereços públicos com HTTPS (o domínio na Hostinger).</p>
                <?php endif; ?>
                <p class="crm-ajuda">Último evento recebido: <strong><?= e(crmFormatarDataHora($ultimoEvento)) ?></strong> · Eventos com erro ou pendentes: <strong><?= $eventosPendentes ?></strong></p>
                <?php if ($eventosPendentes > 0): ?>
                    <form method="POST" action="crm-configuracoes.php">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="acao" value="reprocessar">
                        <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-rotate"></i>Reprocessar eventos</button>
                    </form>
                <?php endif; ?>
            </div>

            <div class="reserva-form-card" id="automacoes">
                <div class="card-header-bar"><i class="fa-solid fa-robot"></i><h3>Automações</h3></div>
                <p class="crm-ajuda">Tudo começa <strong>desligado</strong>. Lembrete e parabéns automáticos precisam do <strong>cron</strong> (veja abaixo); a resposta de fora do horário e os botões do lembrete funcionam sozinhos, no webhook. Variáveis nos textos: <code>{nome}</code> (primeiro nome), <code>{nome_completo}</code>, <code>{saudacao}</code>, <code>{churrascaria}</code>, <code>{proxima_reserva}</code>, <code>{data_reserva}</code>, <code>{hora_reserva}</code>, <code>{pessoas}</code>.</p>
                <form method="POST" action="crm-configuracoes.php" class="crm-form crm-automacoes">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="acao" value="salvar_automacoes">

                    <h4><i class="fa-solid fa-file-lines"></i> Modelo de cada finalidade</h4>
                    <div class="crm-config-grade">
                        <?php
                        $finalidades = [
                            'lembrete' => ['Lembrete de reserva', 'Com botões "Confirmar"/"Cancelar" (resposta rápida), o cliente confirma com um toque.'],
                            'aniversario' => ['Parabéns de aniversário', 'Com oferta, a Meta cobra como marketing.'],
                            'confirmacao' => ['Confirmação de reserva', 'Sai quando a reserva é criada no CRM depois do prazo de 24 h.'],
                            'retomar' => ['Retomar conversa', 'Atalho "Retomar" na conversa que passou das 24 h.'],
                            'pesquisa' => ['Pesquisa de satisfação', 'No dia seguinte à visita, com botões (ex.: Ótimo / Bom / Precisa melhorar).'],
                            'retorno' => ['Recuperar quem sumiu', 'Campanha de retorno para clientes sem reserva há mais de 90 dias.'],
                        ];
                        ?>
                        <?php foreach ($finalidades as $finalidade => [$rotuloFinalidade, $ajudaFinalidade]): ?>
                            <label class="crm-campo"><span><?= e($rotuloFinalidade) ?></span>
                                <select name="modelo_<?= e($finalidade) ?>">
                                    <option value="">Nenhum</option>
                                    <?php foreach ($aprovados as $modelo): ?>
                                        <option value="<?= (int) $modelo['id'] ?>"<?= $ajustes['modelo_' . $finalidade] === (string) $modelo['id'] ? ' selected' : '' ?>><?= e($modelo['nome'] . ' · ' . (CRM_CATEGORIAS_TEMPLATE[$modelo['categoria']] ?? $modelo['categoria']) . ($modelo['exemplo'] ? ' · exemplo' : '')) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <small><?= e($ajudaFinalidade) ?></small></label>
                        <?php endforeach; ?>
                    </div>

                    <h4><i class="fa-solid fa-bell"></i> Lembrete automático das reservas</h4>
                    <div class="crm-form--linha">
                        <label class="crm-interruptor"><input type="checkbox" name="auto_lembrete" value="1"<?= $ajustes['auto_lembrete'] === '1' ? ' checked' : '' ?>><span>Ligado</span></label>
                        <label class="crm-campo crm-campo--curto"><span>Mandar às</span><input type="time" name="auto_lembrete_hora" value="<?= e(crmHoraValida($ajustes['auto_lembrete_hora']) ?? '10:00') ?>"></label>
                        <label class="crm-campo crm-campo--curto"><span>Reservas de</span>
                            <select name="auto_lembrete_dias">
                                <?php foreach ([0 => 'hoje', 1 => 'amanhã', 2 => 'daqui a 2 dias', 3 => 'daqui a 3 dias'] as $dias => $rotuloDias): ?>
                                    <option value="<?= $dias ?>"<?= (int) $ajustes['auto_lembrete_dias'] === $dias ? ' selected' : '' ?>><?= e($rotuloDias) ?></option>
                                <?php endforeach; ?>
                            </select></label>
                    </div>
                    <p class="crm-ajuda">Só para reservas ativas com confirmação <strong>pendente</strong>, um lembrete por reserva (se a data mudar, pode sair outro). Quem pediu para sair nunca recebe.</p>

                    <h4><i class="fa-solid fa-cake-candles"></i> Parabéns automático</h4>
                    <div class="crm-form--linha">
                        <label class="crm-interruptor"><input type="checkbox" name="auto_aniversario" value="1"<?= $ajustes['auto_aniversario'] === '1' ? ' checked' : '' ?>><span>Ligado</span></label>
                        <label class="crm-campo crm-campo--curto"><span>Mandar às</span><input type="time" name="auto_aniversario_hora" value="<?= e(crmHoraValida($ajustes['auto_aniversario_hora']) ?? '09:00') ?>"></label>
                    </div>
                    <p class="crm-ajuda">No dia do aniversário, para os clientes com data de nascimento e telefone. Um parabéns por cliente por ano.</p>

                    <h4><i class="fa-solid fa-star"></i> Pesquisa de satisfação depois da visita</h4>
                    <div class="crm-form--linha">
                        <label class="crm-interruptor"><input type="checkbox" name="auto_pesquisa" value="1"<?= $ajustes['auto_pesquisa'] === '1' ? ' checked' : '' ?>><span>Ligado</span></label>
                        <label class="crm-campo crm-campo--curto"><span>Mandar no dia seguinte às</span><input type="time" name="auto_pesquisa_hora" value="<?= e(crmHoraValida($ajustes['auto_pesquisa_hora']) ?? '11:00') ?>"></label>
                        <label class="crm-campo"><span>Alertar nota baixa para</span>
                            <select name="pesquisa_alerta_funcionario">
                                <option value="0">Todos com aviso ligado</option>
                                <?php foreach ($equipeAtiva as $pessoaEq): ?>
                                    <option value="<?= (int) $pessoaEq['id'] ?>"<?= (int) $ajustes['pesquisa_alerta_funcionario'] === (int) $pessoaEq['id'] ? ' selected' : '' ?>><?= e($pessoaEq['nome']) ?></option>
                                <?php endforeach; ?>
                            </select></label>
                    </div>
                    <div class="crm-config-grade">
                        <label class="crm-campo"><span>Link de avaliação no Google — Churrascaria Pampulha</span>
                            <input type="url" name="pesquisa_link_pampulha" maxlength="500" value="<?= e($ajustes['pesquisa_link_pampulha']) ?>" placeholder="https://g.page/r/.../review"></label>
                        <label class="crm-campo"><span>Link de avaliação no Google — Casarão Itaú</span>
                            <input type="url" name="pesquisa_link_casarao" maxlength="500" value="<?= e($ajustes['pesquisa_link_casarao']) ?>" placeholder="https://g.page/r/.../review"></label>
                    </div>
                    <label class="crm-campo"><span>Resposta automática para nota alta (use <code>{link}</code> para o link do Google)</span>
                        <textarea name="pesquisa_texto_alta" rows="2" maxlength="1000"><?= e($ajustes['pesquisa_texto_alta']) ?></textarea></label>
                    <label class="crm-campo"><span>Resposta para nota alta quando a casa não tem link cadastrado</span>
                        <textarea name="pesquisa_texto_sem_link" rows="2" maxlength="1000"><?= e($ajustes['pesquisa_texto_sem_link']) ?></textarea></label>
                    <label class="crm-campo"><span>Resposta automática para nota baixa (abre alerta para o gerente)</span>
                        <textarea name="pesquisa_texto_baixa" rows="2" maxlength="1000"><?= e($ajustes['pesquisa_texto_baixa']) ?></textarea></label>

                    <h4><i class="fa-solid fa-filter-circle-dollar"></i> Funil de eventos e clientes que sumiram</h4>
                    <div class="crm-form--linha">
                        <label class="crm-interruptor"><input type="checkbox" name="funil_aviso" value="1"<?= $ajustes['funil_aviso'] === '1' ? ' checked' : '' ?>><span>Avisar retornos do funil no celular/computador</span></label>
                        <label class="crm-campo crm-campo--curto"><span>Avisar a partir das</span><input type="time" name="funil_aviso_hora" value="<?= e(crmHoraValida($ajustes['funil_aviso_hora']) ?? '09:00') ?>"></label>
                        <label class="crm-campo crm-campo--curto"><span>"Quem sumiu": dias sem reserva</span><input type="number" name="retorno_dias" min="7" max="3650" value="<?= (int) ($ajustes['retorno_dias'] ?: 90) ?>"></label>
                    </div>
                    <p class="crm-ajuda">Precisa limpar o cadastro antes das campanhas? <a href="clientes-duplicados.php">Abrir limpeza de clientes duplicados</a>.</p>

                    <h4><i class="fa-solid fa-hand-pointer"></i> Botões do lembrete</h4>
                    <label class="crm-interruptor"><input type="checkbox" name="auto_confirmar_botao" value="1"<?= $ajustes['auto_confirmar_botao'] === '1' ? ' checked' : '' ?>><span>"Confirmar" confirma a reserva sozinho (fica "Confirmado" no painel e no histórico de alterações)</span></label>
                    <label class="crm-campo"><span>Resposta automática ao confirmar (vazio = sem resposta)</span>
                        <textarea name="texto_confirmado" rows="2" maxlength="1000"><?= e($ajustes['texto_confirmado']) ?></textarea></label>
                    <label class="crm-interruptor"><input type="checkbox" name="auto_cancelar_botao" value="1"<?= $ajustes['auto_cancelar_botao'] === '1' ? ' checked' : '' ?>><span>"Cancelar" cancela a reserva sozinho (desligado: a equipe recebe um alerta na conversa e cancela com um clique)</span></label>
                    <label class="crm-campo"><span>Resposta automática ao pedido de cancelamento</span>
                        <textarea name="texto_cancelamento" rows="2" maxlength="1000"><?= e($ajustes['texto_cancelamento']) ?></textarea></label>

                    <h4><i class="fa-solid fa-calendar-plus"></i> Reserva criada pelo CRM</h4>
                    <label class="crm-campo"><span>Mensagem ao cliente (dentro das 24 h; depois disso sai o modelo de confirmação)</span>
                        <textarea name="texto_reserva_criada" rows="2" maxlength="1000"><?= e($ajustes['texto_reserva_criada']) ?></textarea></label>

                    <h4><i class="fa-solid fa-moon"></i> Fora do horário de atendimento
                        <?= $abertoAgora ? '<span class="crm-selo crm-selo--verde">aberto agora</span>' : '<span class="crm-selo crm-selo--cinza">fechado agora</span>' ?></h4>
                    <label class="crm-interruptor"><input type="checkbox" name="ausencia_ativa" value="1"<?= $ajustes['ausencia_ativa'] === '1' ? ' checked' : '' ?>><span>Responder sozinho quando alguém escrever fora do horário (uma vez por período fechado; WhatsApp, Messenger e Instagram)</span></label>
                    <label class="crm-campo"><span>Mensagem</span>
                        <textarea name="ausencia_texto" rows="3" maxlength="1000"><?= e($ajustes['ausencia_texto']) ?></textarea></label>
                    <div class="crm-tabela-rolagem">
                        <table class="crm-tabela crm-horarios">
                            <thead><tr><th>Dia</th><th>Abre?</th><th>Das</th><th>Até</th></tr></thead>
                            <tbody>
                                <?php foreach ([1, 2, 3, 4, 5, 6, 0] as $dia): ?>
                                    <tr>
                                        <td><?= e(mb_convert_case(CRM_DIAS_SEMANA[$dia], MB_CASE_TITLE, 'UTF-8')) ?></td>
                                        <td><input type="checkbox" name="aberto[<?= $dia ?>]" value="1" aria-label="Abre <?= in_array($dia, [0, 6], true) ? 'no' : 'na' ?> <?= e(CRM_DIAS_SEMANA[$dia]) ?>"<?= $horarios[$dia]['aberto'] ? ' checked' : '' ?>></td>
                                        <td><input type="time" name="de[<?= $dia ?>]" value="<?= e($horarios[$dia]['de']) ?>" aria-label="Abre às"></td>
                                        <td><input type="time" name="ate[<?= $dia ?>]" value="<?= e($horarios[$dia]['ate']) ?>" aria-label="Fecha às"></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="crm-ajuda">Horário que passa da meia-noite vale (ex.: das 18:00 até 01:00). Fora do horário a conversa continua em "Aguardando" para alguém responder quando abrir.</p>

                    <?php // Barra presa no rodapé da tela enquanto o formulário (longo) está à vista: o Salvar fica sempre ao alcance. ?>
                    <div class="crm-salvar-fixo">
                        <span class="crm-salvar-aviso" data-aviso-alterado hidden><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i> Alterações não salvas</span>
                        <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-floppy-disk"></i>Salvar automações</button>
                    </div>
                </form>

                <h4><i class="fa-solid fa-clock"></i> Cron (lembrete e parabéns automáticos, fila de envios)</h4>
                <p class="crm-ajuda">Última execução: <strong><?= e(crmFormatarDataHora($ajustes['cron_ultima_execucao'] !== '' ? $ajustes['cron_ultima_execucao'] : null)) ?></strong><?= $ajustes['cron_ultimo_resumo'] !== '' ? ' · ' . e($ajustes['cron_ultimo_resumo']) : '' ?></p>
                <p class="crm-ajuda">Na Hostinger: hPanel → Avançado → <strong>Cron Jobs</strong> → "Comando personalizado", a cada 15 minutos (<code>*/15 * * * *</code>), com o comando:</p>
                <div class="crm-copiar">
                    <input type="text" readonly value="<?= e('php ' . $caminhoCron) ?>" id="crm-comando-cron" aria-label="Comando do cron">
                    <button type="button" class="btn btn-outline btn-sm" onclick="navigator.clipboard.writeText(document.getElementById('crm-comando-cron').value); this.textContent = 'Copiado';">Copiar</button>
                </div>
                <form method="POST" action="crm-configuracoes.php">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="acao" value="rodar_automacoes">
                    <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-play"></i>Rodar automações agora</button>
                </form>
            </div>

            <div class="reserva-form-card" id="menu">
                <div class="card-header-bar"><i class="fa-solid fa-list-ul"></i><h3>Botões e menu interativo (WhatsApp, Messenger e Instagram)</h3></div>
                <p class="crm-ajuda">No WhatsApp, até <strong>3 opções</strong> saem como botões diretos; <strong>4 a 10 opções</strong> saem como menu em lista ("Ver opções"). No Messenger e no Instagram saem como botões de resposta rápida. Quando o cliente toca numa opção, o CRM responde sozinho com o texto configurado abaixo. Você também pode enviar o menu manualmente em qualquer conversa.</p>
                <form method="POST" action="crm-configuracoes.php" class="crm-form">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="acao" value="salvar_menu">
                    <label class="crm-interruptor">
                        <input type="checkbox" name="menu_auto" value="1"<?= $ajustes['menu_auto'] === '1' ? ' checked' : '' ?>>
                        <span>Enviar este menu automaticamente quando um cliente iniciar conversa (no máximo uma vez a cada 12 h, só dentro do horário de atendimento)</span>
                    </label>
                    <label class="crm-campo"><span>Texto de abertura do menu (aceita <code>{saudacao}</code>, <code>{nome}</code>, <code>{churrascaria}</code>)</span>
                        <textarea name="menu_texto" rows="2" maxlength="1024" required><?= e($ajustes['menu_texto'] ?: CRM_AJUSTES_PADRAO['menu_texto']) ?></textarea></label>

                    <h4>Opções do menu (deixe o título vazio para remover uma opção)</h4>
                    <div class="crm-menu-editor">
                        <?php $totalSlots = max(count($menuOpcoes) + 1, 5); ?>
                        <?php for ($i = 0; $i < min($totalSlots, 10); $i++): $op = $menuOpcoes[$i] ?? ['chave' => '', 'titulo' => '', 'descricao' => '', 'resposta' => '', 'chamar_equipe' => false]; ?>
                            <div class="crm-menu-editor-item">
                                <input type="hidden" name="menu_op[<?= $i ?>][chave]" value="<?= e($op['chave']) ?>">
                                <div class="crm-form-grade">
                                    <label class="crm-campo"><span>Título do botão (máx. 24 letras)</span>
                                        <input type="text" name="menu_op[<?= $i ?>][titulo]" maxlength="24" value="<?= e($op['titulo']) ?>" placeholder="Ex.: Fazer reserva"></label>
                                    <label class="crm-campo"><span>Descrição curta (aparece na lista do WhatsApp)</span>
                                        <input type="text" name="menu_op[<?= $i ?>][descricao]" maxlength="72" value="<?= e($op['descricao']) ?>" placeholder="Ex.: Agendar mesa"></label>
                                    <label class="crm-campo crm-campo--largo"><span>Resposta automática ao tocar nesta opção</span>
                                        <textarea name="menu_op[<?= $i ?>][resposta]" rows="2" maxlength="1500" placeholder="Texto enviado automaticamente quando o cliente escolher esta opção"><?= e($op['resposta']) ?></textarea></label>
                                </div>
                                <label class="crm-check">
                                    <input type="checkbox" name="menu_op[<?= $i ?>][chamar_equipe]" value="1"<?= !empty($op['chamar_equipe']) ? ' checked' : '' ?>>
                                    <span>Destacar na conversa que o cliente pediu atendimento humano</span>
                                </label>
                            </div>
                        <?php endfor; ?>
                    </div>
                    <div class="crm-botoes">
                        <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-floppy-disk"></i>Salvar menu com botões</button>
                    </div>
                </form>
                <form method="POST" action="crm-configuracoes.php" class="crm-form-separado" onsubmit="return confirm('Restaurar as 4 opções padrão (Fazer reserva, Ver cardápio, Endereço e Falar com atendente)?')">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="acao" value="restaurar_menu">
                    <button type="submit" class="crm-link-botao"><i class="fa-solid fa-rotate-left"></i> Restaurar opções padrão</button>
                </form>
            </div>

            <div class="reserva-form-card" id="ia">
                <div class="card-header-bar"><i class="fa-solid fa-wand-magic-sparkles"></i><h3>Respostas sugeridas por IA (opcional)</h3></div>
                <p class="crm-faixa crm-faixa--aviso"><i class="fa-solid fa-circle-info"></i> <span><strong>Opcional e paga por uso:</strong> cada clique em "Sugerir com IA" na conversa consulta a API da Anthropic (cobrança em dólar por token). A IA <strong>nunca envia mensagem sozinha</strong> — apenas sugere 3 respostas para a equipe revisar e enviar.</span></p>
                <div class="crm-tabela-rolagem"><table class="crm-tabela">
                    <thead><tr><th>Configuração no config.php</th><th>Situação</th><th>Valor</th></tr></thead>
                    <tbody>
                        <tr>
                            <td>ANTHROPIC_API_KEY (chave da API)</td>
                            <td><?= crmIaConfigurada() ? '<span class="crm-selo crm-selo--verde"><i class="fa-solid fa-circle-check"></i> Preenchido</span>' : '<span class="crm-selo crm-selo--ambar"><i class="fa-solid fa-circle-minus"></i> Falta</span>' ?></td>
                            <td><code><?= e(crmIaConfigurada() ? crmMascarar($config['ia_chave']) : '---') ?></code></td>
                        </tr>
                        <tr>
                            <td>CRM_IA_MODELO (modelo usado)</td>
                            <td><span class="crm-selo crm-selo--azul">Ativo</span></td>
                            <td><code><?= e(crmIaModelo()) ?></code></td>
                        </tr>
                    </tbody>
                </table></div>
                <p class="crm-ajuda">Uso hoje: <strong><?= $iaUsosHoje ?></strong> de <?= (int) ($ajustes['ia_limite_dia'] ?: 100) ?> sugestão(ões) · Neste mês: <strong><?= $iaResumoMes['pedidos'] ?></strong> pedido(s) (<?= number_format($iaResumoMes['entrada'], 0, ',', '.') ?> tokens entrada / <?= number_format($iaResumoMes['saida'], 0, ',', '.') ?> saída).</p>
                <form method="POST" action="crm-configuracoes.php" class="crm-form">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="acao" value="salvar_ia">
                    <div class="crm-form--linha">
                        <label class="crm-interruptor"><input type="checkbox" name="ia_ativa" value="1"<?= $ajustes['ia_ativa'] === '1' ? ' checked' : '' ?><?= !crmIaConfigurada() ? ' disabled' : '' ?>><span>Mostrar botão "Sugerir com IA" nas conversas</span></label>
                        <label class="crm-campo crm-campo--curto"><span>Limite de sugestões por dia</span><input type="number" name="ia_limite_dia" min="1" max="2000" value="<?= (int) ($ajustes['ia_limite_dia'] ?: 100) ?>"></label>
                    </div>
                    <label class="crm-campo"><span>Cardápio, preços, horários, endereços e regras das casas (a IA só pode responder usando o que está aqui)</span>
                        <textarea name="ia_informacoes" rows="8" maxlength="8000" placeholder="Ex.:&#10;Churrascaria Pampulha: endereço, horário de funcionamento, preço do rodízio (seg-sex / fim de semana / criança), estacionamento, regras de aniversariante...&#10;&#10;Casarão Itaú: endereço, horários, valores e espaços para eventos..."><?= e($ajustes['ia_informacoes']) ?></textarea></label>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-floppy-disk"></i>Salvar ajustes da IA</button>
                </form>
            </div>

            <div class="reserva-form-card" id="avisos">
                <div class="card-header-bar"><i class="fa-solid fa-bell"></i><h3>Avisos com o CRM fechado</h3></div>
                <p class="crm-ajuda">Mensagem nova e conversa transferida para você aparecem como notificação no celular ou no computador, mesmo com o CRM fechado. Quem recebe: o responsável pela conversa; sem responsável, todos que ligaram o aviso.</p>
                <ul class="crm-ajuda">
                    <li><strong>Computador e Android:</strong> abra o CRM, clique no sino <i class="fa-regular fa-bell"></i> no topo da lista de conversas e permita as notificações.</li>
                    <li><strong>iPhone (iOS 16.4 ou mais novo):</strong> no Safari, toque em Compartilhar &gt; <em>Adicionar à Tela de Início</em>, abra o sistema pelo ícone, entre no CRM e toque no sino. Pelo Safari comum o iPhone não deixa.</li>
                    <li>O texto do aviso vai cifrado: o serviço de avisos do Google/Apple não consegue ler.</li>
                </ul>
                <?php $aparelhosPush = crmPushInscricoesDe($pdo, (int) $_SESSION['funcionario_id']); ?>
                <h4>Seus aparelhos com aviso ligado</h4>
                <?php if ($aparelhosPush === []): ?>
                    <p class="crm-ajuda" id="crm-aparelhos-vazio">Nenhum ainda.</p>
                <?php else: ?>
                    <ul class="crm-aparelhos">
                        <?php foreach ($aparelhosPush as $aparelho): ?>
                            <li>
                                <i class="fa-solid <?= preg_match('/Android|iPhone|iPad/', (string) $aparelho['navegador']) ? 'fa-mobile-screen' : 'fa-desktop' ?>" aria-hidden="true"></i>
                                <span><?= e($aparelho['navegador'] ?: 'Navegador') ?>
                                    <small>Ligado em <?= e(crmFormatarDataHora($aparelho['criado_em'])) ?> · último aviso: <?= $aparelho['ultimo_envio_em'] ? e(crmFormatarDataHora($aparelho['ultimo_envio_em'])) : 'nenhum ainda' ?><?= (int) $aparelho['falhas'] > 0 ? ' · ' . (int) $aparelho['falhas'] . ' falha(s) seguidas' : '' ?></small></span>
                                <button type="button" class="btn btn-outline btn-sm" data-remover-aparelho="<?= (int) $aparelho['id'] ?>"><i class="fa-solid fa-trash-can"></i>Remover</button>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <button type="button" class="btn btn-outline btn-sm" id="crm-testar-aviso"><i class="fa-solid fa-paper-plane"></i>Enviar aviso de teste</button>
                <p class="crm-ajuda" id="crm-resultado-aviso" role="status" aria-live="polite"></p>
            </div>

            <div class="reserva-form-card" id="modelos">
                <div class="card-header-bar"><i class="fa-solid fa-file-lines"></i><h3>Modelos do WhatsApp (templates)</h3></div>
                <p class="crm-ajuda">Os modelos são criados e aprovados no Gerenciador do WhatsApp da Meta. Aqui se sincroniza a lista e se diz <strong>de onde vem cada variável</strong> (<code>{{1}}</code> = primeiro nome, <code>{{2}}</code> = dia da reserva...), para o CRM preencher sozinho nos lembretes, parabéns e campanhas. Modelos com cabeçalho de mídia, variáveis nomeadas ou botão dinâmico aparecem como "não suportado". Textos sugeridos para criar na Meta: README, seção CRM.</p>
                <div class="crm-botoes">
                    <form method="POST" action="crm-configuracoes.php">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="acao" value="sincronizar_modelos">
                        <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-rotate"></i>Sincronizar modelos</button>
                    </form>
                    <?php if (!crmWhatsappConfigurado()): ?>
                        <form method="POST" action="crm-configuracoes.php">
                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                            <input type="hidden" name="acao" value="criar_exemplos">
                            <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-flask"></i>Criar modelos de exemplo (modo de teste)</button>
                        </form>
                    <?php endif; ?>
                </div>
                <?php if ($modelos === []): ?>
                    <p class="crm-vazio">Nenhum modelo sincronizado.</p>
                <?php else: ?>
                    <div class="crm-tabela-rolagem">
                        <table class="crm-tabela">
                            <thead><tr><th>Nome</th><th>Categoria</th><th>Situação</th><th>Texto e botões</th><th>Variáveis</th></tr></thead>
                            <tbody>
                                <?php foreach ($modelos as $modelo): ?>
                                    <tr id="modelo-<?= (int) $modelo['id'] ?>">
                                        <td><strong><?= e($modelo['nome']) ?></strong><br><span class="crm-ajuda"><?= e($modelo['idioma']) ?></span>
                                            <?= $modelo['exemplo'] ? '<br><span class="crm-selo crm-selo--cinza">exemplo</span>' : '' ?></td>
                                        <td><?= e(CRM_CATEGORIAS_TEMPLATE[$modelo['categoria']] ?? $modelo['categoria']) ?></td>
                                        <td>
                                            <?= $modelo['status'] === 'APPROVED' ? '<span class="crm-selo crm-selo--verde">Aprovado</span>' : '<span class="crm-selo crm-selo--ambar">' . e($modelo['status']) . '</span>' ?>
                                            <?= !$modelo['suportado'] ? '<br><span class="crm-selo crm-selo--cinza">Não suportado: ' . e($modelo['motivo']) . '</span>' : '' ?>
                                        </td>
                                        <td class="crm-tabela-texto"><?= nl2br(e($modelo['corpo'])) ?>
                                            <?php $botoesModelo = crmBotoesTemplate($modelo); ?>
                                            <?php if ($botoesModelo !== []): ?>
                                                <div class="crm-msg-botoes"><?php foreach ($botoesModelo as $botao): ?><span class="crm-msg-botao"><?= e($botao['texto']) ?></span><?php endforeach; ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="crm-mapa-celula">
                                            <?php if ((int) $modelo['variaveis'] === 0): ?>
                                                <span class="crm-ajuda">Sem variáveis</span>
                                            <?php else: ?>
                                                <form method="POST" action="crm-configuracoes.php" class="crm-mapa-variaveis">
                                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                                    <input type="hidden" name="acao" value="salvar_mapa">
                                                    <input type="hidden" name="template_id" value="<?= (int) $modelo['id'] ?>">
                                                    <?php foreach (crmMapaVariaveis($modelo) as $indice => $item): ?>
                                                        <div class="crm-mapa-linha">
                                                            <span>{{<?= $indice + 1 ?>}}</span>
                                                            <select name="mapa[<?= $indice ?>][fonte]" data-mapa-fonte aria-label="De onde vem a variável <?= $indice + 1 ?>">
                                                                <?php foreach (CRM_FONTES_VARIAVEL as $valorFonte => $rotuloFonte): ?>
                                                                    <option value="<?= e($valorFonte) ?>"<?= $item['fonte'] === $valorFonte ? ' selected' : '' ?>><?= e($rotuloFonte) ?></option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                            <input type="text" name="mapa[<?= $indice ?>][texto]" value="<?= e($item['texto']) ?>" maxlength="300" placeholder="Texto fixo" data-mapa-texto<?= $item['fonte'] !== 'fixo' ? ' hidden' : '' ?>>
                                                        </div>
                                                    <?php endforeach; ?>
                                                    <button type="submit" class="btn btn-outline btn-sm">Salvar variáveis</button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <div class="reserva-form-card" id="custo">
                <div class="card-header-bar"><i class="fa-solid fa-sack-dollar"></i><h3>Custo estimado do WhatsApp</h3></div>
                <form method="GET" action="crm-configuracoes.php#custo" class="crm-form--linha">
                    <label class="crm-campo"><span>Mês</span>
                        <select name="mes" onchange="this.form.submit()">
                            <?php foreach ($mesesOpcoes as $valorMes => $rotuloMes): ?>
                                <option value="<?= e($valorMes) ?>"<?= $valorMes === $mesCusto ? ' selected' : '' ?>><?= e($rotuloMes) ?></option>
                            <?php endforeach; ?>
                        </select></label>
                </form>
                <div class="crm-tabela-rolagem"><table class="crm-tabela">
                    <thead><tr><th>Tipo</th><th>Cobradas</th><th>Grátis</th><th>Preço (R$)</th><th>Custo</th></tr></thead>
                    <tbody>
                        <tr><td>Respostas dentro de 24 h</td><td>---</td><td><?= $custo['respostas_gratis'] ?></td><td>grátis</td><td><?= crmDinheiro(0) ?></td></tr>
                        <?php foreach ($custo['linhas'] as $linha): ?>
                            <tr><td>Modelo de <?= e($linha['categoria']) ?></td><td><?= $linha['cobradas'] ?></td><td><?= $linha['gratis'] ?></td><td><?= e(number_format($linha['preco'], 4, ',', '.')) ?></td><td><?= crmDinheiro($linha['custo']) ?></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr><th colspan="4">Total estimado</th><th><?= crmDinheiro($custo['total']) ?></th></tr>
                        <tr><th colspan="4">Com IOF de <?= e(number_format($config['iof'] * 100, 1, ',', '')) ?>% (cobrança em dólar no cartão)</th><th><?= crmDinheiro($custo['total_com_iof']) ?></th></tr>
                    </tfoot>
                </table></div>
                <p class="crm-ajuda">Estimativa com dólar a R$ <?= e(number_format($config['dolar'], 2, ',', '.')) ?> e os preços da tabela da Meta para o Brasil configurados no <code>config.php</code> (<code>CRM_PRECO_*_USD</code>). Modelo de utilidade enviado dentro das 24 h não é cobrado. Mensagens simuladas e que falharam não entram. Messenger e Instagram são grátis. Confira sempre a fatura real no Gerenciador de Negócios da Meta.</p>
            </div>

            <div class="reserva-form-card" id="etiquetas">
                <div class="card-header-bar"><i class="fa-solid fa-tags"></i><h3>Etiquetas</h3></div>
                <form method="POST" action="crm-configuracoes.php" class="crm-form--linha">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="acao" value="criar_etiqueta">
                    <label class="crm-campo"><span>Nome</span><input type="text" name="nome" maxlength="40" required placeholder="Ex.: Evento"></label>
                    <label class="crm-campo crm-campo--cor"><span>Cor</span><input type="color" name="cor" value="#8b2e2e"></label>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i>Salvar etiqueta</button>
                </form>
                <form method="POST" action="crm-configuracoes.php" class="crm-form-separado">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="acao" value="sugerir_etiquetas">
                    <button type="submit" class="crm-link-botao crm-link-botao--acao"><i class="fa-solid fa-wand-magic-sparkles"></i> Adicionar etiquetas sugeridas (<?= e(mb_strtolower(implode(', ', array_keys(CRM_ETIQUETAS_SUGERIDAS)))) ?>)</button>
                </form>
                <?php if ($etiquetas === []): ?>
                    <p class="crm-vazio">Nenhuma etiqueta ainda.</p>
                <?php else: ?>
                    <ul class="crm-lista-config">
                        <?php foreach ($etiquetas as $etiqueta): ?>
                            <li>
                                <?= crmSeloEtiqueta($etiqueta) ?> <span class="crm-ajuda"><?= (int) $etiqueta['usos'] ?> conversa(s)</span>
                                <form method="POST" action="crm-configuracoes.php" onsubmit="return confirm('Excluir a etiqueta? Ela sai de todas as conversas.')">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                    <input type="hidden" name="acao" value="excluir_etiqueta">
                                    <input type="hidden" name="id" value="<?= (int) $etiqueta['id'] ?>">
                                    <button type="submit" class="crm-link-botao"><i class="fa-solid fa-trash"></i> Excluir</button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>

            <div class="reserva-form-card" id="respostas">
                <div class="card-header-bar"><i class="fa-solid fa-bolt"></i><h3>Respostas rápidas</h3></div>
                <p class="crm-ajuda">Na conversa, digite <code>/</code> e o atalho (ou clique no raio). Variáveis: <code>{nome}</code> (primeiro nome), <code>{nome_completo}</code>, <code>{saudacao}</code> (bom dia/boa tarde/boa noite), <code>{churrascaria}</code>, <code>{atendente}</code>, e da próxima reserva do cliente: <code>{proxima_reserva}</code>, <code>{data_reserva}</code>, <code>{hora_reserva}</code>, <code>{pessoas}</code>. Salvar um atalho que já existe troca o texto; clique numa resposta para editar.</p>
                <form method="POST" action="crm-configuracoes.php" class="crm-form" id="crm-form-resposta">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="acao" value="salvar_resposta">
                    <label class="crm-campo"><span>Atalho</span><input type="text" name="atalho" maxlength="30" required placeholder="horario" pattern="[A-Za-z0-9_\-]+"></label>
                    <label class="crm-campo"><span>Texto</span><textarea name="texto" rows="3" maxlength="2000" required placeholder="{saudacao}, {nome}! Funcionamos de terça a domingo, das 11h às 16h."></textarea></label>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-floppy-disk"></i>Salvar resposta</button>
                </form>
                <form method="POST" action="crm-configuracoes.php" class="crm-form-separado">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="acao" value="sugerir_respostas">
                    <button type="submit" class="crm-link-botao crm-link-botao--acao"><i class="fa-solid fa-wand-magic-sparkles"></i> Adicionar respostas sugeridas (<?= e(implode(', ', array_map(fn ($a) => '/' . $a, array_keys(CRM_RESPOSTAS_SUGERIDAS)))) ?>)</button>
                </form>
                <?php if ($respostas !== []): ?>
                    <ul class="crm-lista-config">
                        <?php foreach ($respostas as $resposta): ?>
                            <li>
                                <button type="button" class="crm-resposta-editar" data-atalho="<?= e($resposta['atalho']) ?>" data-texto="<?= e($resposta['texto']) ?>" title="Editar">
                                    <strong>/<?= e($resposta['atalho']) ?></strong><br><span class="crm-ajuda"><?= nl2br(e($resposta['texto'])) ?></span></button>
                                <form method="POST" action="crm-configuracoes.php" onsubmit="return confirm('Excluir esta resposta rápida?')">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                    <input type="hidden" name="acao" value="excluir_resposta">
                                    <input type="hidden" name="id" value="<?= (int) $resposta['id'] ?>">
                                    <button type="submit" class="crm-link-botao"><i class="fa-solid fa-trash"></i> Excluir</button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>

            <div class="reserva-form-card" id="simulador">
                <div class="card-header-bar"><i class="fa-solid fa-flask"></i><h3>Simulador de mensagem recebida</h3></div>
                <p class="crm-ajuda">Cria uma mensagem como se o cliente tivesse escrito, passando pelo mesmo caminho do webhook (sem a assinatura). Serve para testar o CRM antes de conectar a Meta. Escreva "SAIR" para testar o descadastro, ou "Mesa para 6 sábado às 20h" para ver a sugestão de reserva na ficha. Nos modelos com botões enviados no modo de teste, os botões do balão simulam o toque do cliente (ex.: "Confirmar presença" confirma a reserva).</p>
                <form method="POST" action="crm-configuracoes.php" class="crm-form" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="acao" value="simular">
                    <div class="crm-form--linha">
                        <label class="crm-campo"><span>Canal</span>
                            <select name="canal">
                                <?php foreach (CRM_CANAIS as $chaveCanal => $rotuloCanal): ?>
                                    <option value="<?= e($chaveCanal) ?>"><?= e($rotuloCanal) ?></option>
                                <?php endforeach; ?>
                            </select></label>
                        <?php if (crmTemVariasContas()): ?>
                            <label class="crm-campo"><span>Conta que recebe</span>
                                <select name="conta_indice">
                                    <?php for ($indiceSim = 1; $indiceSim <= CRM_CONTAS_MAX; $indiceSim++): ?>
                                        <option value="<?= $indiceSim ?>">Conta <?= $indiceSim ?><?= $indiceSim === 1 ? ' (principal)' : '' ?></option>
                                    <?php endfor; ?>
                                </select></label>
                        <?php endif; ?>
                        <label class="crm-campo"><span>Telefone (WhatsApp) ou ID (Messenger/Instagram)</span><input type="text" name="contato" maxlength="30" placeholder="(31) 9XXXX-XXXX"></label>
                        <label class="crm-campo"><span>Nome do perfil</span><input type="text" name="nome" maxlength="200" placeholder="Maria Silva"></label>
                    </div>
                    <label class="crm-campo"><span>Mensagem (ou legenda do arquivo)</span><textarea name="texto" rows="2" maxlength="4096" placeholder="Boa noite! Tem mesa para 6 pessoas sábado às 20h?"></textarea></label>
                    <div class="crm-form--linha">
                        <label class="crm-campo"><span>Arquivo recebido (opcional): foto, áudio, vídeo ou documento</span><input type="file" name="arquivo" accept="image/*,audio/*,video/*,.pdf,.txt,.doc,.docx,.xls,.xlsx"></label>
                        <label class="crm-check"><input type="checkbox" name="figurinha" value="1"> É uma figurinha</label>
                        <label class="crm-check" title="Escreva só o emoji na mensagem. Vale para a última mensagem da conversa deste contato."><input type="checkbox" name="reacao" value="1"> É uma reação (o emoji da mensagem reage à última mensagem da conversa)</label>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-paper-plane"></i>Simular mensagem recebida</button>
                </form>
                <form method="POST" action="crm-configuracoes.php" onsubmit="return confirm('Apagar todas as conversas criadas só pelo simulador?')" class="crm-form-separado">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="acao" value="apagar_simuladas">
                    <button type="submit" class="crm-link-botao"><i class="fa-solid fa-broom"></i> Apagar conversas de teste (só as que têm apenas mensagens simuladas)</button>
                </form>
            </div>
        </div>
    </section>

    <script>
    (function () {
        // Variável de modelo: o campo de texto aparece só para "Texto fixo".
        document.addEventListener('change', function (evento) {
            if (!evento.target.matches('[data-mapa-fonte]')) return;
            var texto = evento.target.parentNode.querySelector('[data-mapa-texto]');
            if (texto) {
                texto.hidden = evento.target.value !== 'fixo';
                texto.required = evento.target.value === 'fixo';
            }
        });
        // Avisos com o CRM fechado: teste e remoção de aparelho (crm-push.php).
        function postarAviso(dados) {
            var corpo = new FormData();
            Object.keys(dados).forEach(function (chave) { corpo.append(chave, dados[chave]); });
            corpo.append('csrf_token', <?= json_encode(csrfToken()) ?>);
            return fetch('crm-push.php', { method: 'POST', body: corpo, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (resposta) { return resposta.json(); })
                .catch(function () { return { ok: false, mensagem: 'Não foi possível falar com o servidor.' }; });
        }
        var botaoTeste = document.getElementById('crm-testar-aviso');
        var resultadoAviso = document.getElementById('crm-resultado-aviso');
        if (botaoTeste) {
            botaoTeste.addEventListener('click', function () {
                botaoTeste.disabled = true;
                resultadoAviso.textContent = 'Enviando…';
                postarAviso({ acao: 'testar' }).then(function (resposta) {
                    botaoTeste.disabled = false;
                    resultadoAviso.textContent = resposta.mensagem || (resposta.ok ? 'Enviado.' : 'Não foi.');
                });
            });
        }
        document.addEventListener('click', function (evento) {
            var remover = evento.target.closest('[data-remover-aparelho]');
            if (!remover || !confirm('Parar de mandar avisos para este aparelho?')) return;
            remover.disabled = true;
            postarAviso({ acao: 'remover', id: remover.getAttribute('data-remover-aparelho') }).then(function (resposta) {
                if (resposta.ok) remover.closest('li').remove();
                else remover.disabled = false;
            });
        });

        // Abas dos ajustes: uma seção por vez, escolhida pelo #endereço (os avisos depois de salvar já voltam
        // com o # da seção). Um # de dentro de uma seção (ex.: #modelo-12) abre a aba dela e rola até ele.
        var abas = Array.prototype.slice.call(document.querySelectorAll('[data-aba-ajuste]'));
        var secoes = abas.map(function (aba) { return document.getElementById(aba.getAttribute('data-aba-ajuste')); }).filter(Boolean);
        var formAutomacoes = document.querySelector('.crm-automacoes');
        var alterado = false;
        function mostrarAba() {
            var alvo = window.location.hash ? document.getElementById(decodeURIComponent(window.location.hash.slice(1))) : null;
            var secao = alvo ? (secoes.indexOf(alvo) !== -1 ? alvo : alvo.closest('.reserva-form-card')) : null;
            if (!secao || secoes.indexOf(secao) === -1) secao = secoes[0];
            secoes.forEach(function (item) { item.hidden = item !== secao; });
            abas.forEach(function (aba) {
                var ativa = aba.getAttribute('data-aba-ajuste') === secao.id;
                aba.classList.toggle('is-ativa', ativa);
                if (ativa) aba.setAttribute('aria-current', 'page'); else aba.removeAttribute('aria-current');
            });
            if (alvo && alvo !== secao) alvo.scrollIntoView({ block: 'center', behavior: 'instant' });
            else window.scrollTo({ top: 0, behavior: 'instant' });
        }
        // As abas ficam presas logo abaixo do menu do topo (que muda de altura com a largura da tela).
        function posicionarAbas() {
            var barraAbas = document.getElementById('crm-ajustes-abas');
            var menu = document.querySelector('.navbar');
            if (barraAbas && menu) barraAbas.style.top = (menu.getBoundingClientRect().height + 8) + 'px';
        }
        if (secoes.length) {
            document.body.classList.add('crm-ajustes-com-abas');
            posicionarAbas();
            window.addEventListener('resize', posicionarAbas);
            // O navegador já pulou para o #seção ao abrir: volta ao topo (barra do CRM e aviso à vista).
            mostrarAba();
            window.addEventListener('hashchange', function () { mostrarAba(); });
            abas.forEach(function (aba) {
                aba.addEventListener('click', function (evento) {
                    if (alterado && aba.getAttribute('data-aba-ajuste') !== 'automacoes'
                        && !confirm('As automações têm alterações não salvas. Sair da aba sem salvar?')) {
                        evento.preventDefault();
                        return;
                    }
                    // Troca o # sem pular a página para a seção (a aba já mostra o topo dela).
                    evento.preventDefault();
                    history.replaceState(null, '', '#' + aba.getAttribute('data-aba-ajuste'));
                    mostrarAba();
                });
            });
        }
        // Automações: avisa o que ainda não foi salvo e pergunta antes de sair da página.
        if (formAutomacoes) {
            var avisoAlterado = formAutomacoes.querySelector('[data-aviso-alterado]');
            var marcar = function () { alterado = true; if (avisoAlterado) avisoAlterado.hidden = false; };
            formAutomacoes.addEventListener('input', marcar);
            formAutomacoes.addEventListener('change', marcar);
            formAutomacoes.addEventListener('submit', function () { alterado = false; });
            window.addEventListener('beforeunload', function (evento) {
                if (!alterado) return;
                evento.preventDefault();
                evento.returnValue = '';
            });
        }
        // Clique numa resposta rápida: carrega no formulário para editar.
        document.addEventListener('click', function (evento) {
            var botao = evento.target.closest('.crm-resposta-editar');
            var form = document.getElementById('crm-form-resposta');
            if (!botao || !form) return;
            form.querySelector('[name="atalho"]').value = botao.getAttribute('data-atalho');
            form.querySelector('[name="texto"]').value = botao.getAttribute('data-texto');
            form.scrollIntoView({ behavior: 'smooth', block: 'center' });
            form.querySelector('[name="texto"]').focus();
        });
    })();
    </script>
    <?php renderizarControleSessao(); ?>
</body>
</html>
