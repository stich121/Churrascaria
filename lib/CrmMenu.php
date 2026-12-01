<?php
// Botões e menu interativo no WhatsApp, Messenger e Instagram.
// - Padrão: "Fazer reserva", "Ver cardápio", "Endereço" e "Falar com atendente".
// - No WhatsApp: até 3 opções saem como botões diretos (interactive type=button); 4 a 10 opções saem como
//   lista interativa (interactive type=list, porque a API do WhatsApp limita type=button a 3 botões).
// - No Messenger e Instagram: saem como respostas rápidas (quick_replies, até 13 opções).
// - Cada opção tem payload "crm:menu:<chave>": quando o cliente toca, o webhook responde sozinho com o texto
//   configurado da opção (e, em "Falar com atendente", avisa a equipe na conversa).
// - Pode ser enviado manualmente na conversa (menu padrão ou botões avulsos) ou automaticamente na chegada
//   de uma nova conversa (quando menu_auto = 1 em Ajustes do CRM).
// Não depende de sessão nem do auth.php.

const CRM_MENU_OPCOES_PADRAO = [
    [
        'chave' => 'reserva',
        'titulo' => 'Fazer reserva',
        'descricao' => 'Agendar mesa para almoço ou jantar',
        'resposta' => "Ótimo, {nome}! Para fazer sua reserva, envie por favor:\n• Unidade (Pampulha ou Casarão Itaú)\n• Data e horário\n• Número de pessoas\n• Se é alguma comemoração (aniversário, confraternização...)",
        'chamar_equipe' => false,
    ],
    [
        'chave' => 'cardapio',
        'titulo' => 'Ver cardápio',
        'descricao' => 'Rodízio, cortes e opções da casa',
        'resposta' => 'Trabalhamos com rodízio completo de carnes nobres, buffet variado e sobremesas. Edite este texto em Ajustes do CRM > Menu com botões para colocar o link do cardápio ou os valores atualizados.',
        'chamar_equipe' => false,
    ],
    [
        'chave' => 'endereco',
        'titulo' => 'Endereço',
        'descricao' => 'Onde ficamos e horários',
        'resposta' => 'Edite este texto em Ajustes do CRM > Menu com botões para colocar o endereço completo, link do Google Maps e horários das unidades Pampulha e Casarão Itaú.',
        'chamar_equipe' => false,
    ],
    [
        'chave' => 'atendente',
        'titulo' => 'Falar com atendente',
        'descricao' => 'Conversar com nossa equipe',
        'resposta' => 'Perfeito, {nome}! Já avisamos nossa equipe e em instantes alguém te atende por aqui. Se quiser, já pode adiantar sua dúvida.',
        'chamar_equipe' => true,
    ],
];

/** Opções do menu salvas em crm_ajustes (ou o padrão). Cada opção: chave, titulo, descricao, resposta, chamar_equipe. */
function crmMenuOpcoes(PDO $pdo): array
{
    $salvo = json_decode(crmAjuste($pdo, 'menu_opcoes'), true);
    if (!is_array($salvo) || $salvo === []) {
        return CRM_MENU_OPCOES_PADRAO;
    }

    $lista = [];
    $usadas = [];
    foreach ($salvo as $item) {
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
            $chave = 'op_' . (count($lista) + 1);
        }
        $usadas[$chave] = true;
        $lista[] = [
            'chave' => mb_substr($chave, 0, 24),
            'titulo' => $titulo,
            'descricao' => trim(mb_substr(crmLimparTexto((string) ($item['descricao'] ?? ''), 100), 0, 72)),
            'resposta' => crmLimparTexto((string) ($item['resposta'] ?? ''), 1500),
            'chamar_equipe' => !empty($item['chamar_equipe']),
        ];
        if (count($lista) >= 10) {
            break;
        }
    }

    return $lista !== [] ? $lista : CRM_MENU_OPCOES_PADRAO;
}

/**
 * Envia uma mensagem com botões ou lista interativa (menu padrão ou opções avulsas).
 * $opcoes: [['id' => 'crm:menu:...', 'titulo' => '...', 'descricao' => '...'], ...].
 * Só funciona dentro da janela de 24 h (regra da Meta para mensagens interativas).
 */
function crmEnviarInterativo(PDO $pdo, array $conversa, string $texto, array $opcoes, array $autor, array $extra = []): array
{
    $falha = fn (string $erro) => ['ok' => false, 'erro' => $erro, 'mensagem_id' => null];

    $texto = crmLimparTexto($texto, 1024);
    if ($texto === '') {
        return $falha('Escreva o texto antes das opções.');
    }
    if (!empty($conversa['descadastrado'])) {
        return $falha('Este contato pediu para não receber mensagens.');
    }

    $janela = crmJanela($conversa);
    if ($janela['estado'] === 'fechada') {
        return $falha($conversa['canal'] === 'whatsapp'
            ? 'Passou o prazo de 24 horas: mensagens com botões só saem dentro das 24 h (fora disso, use modelo aprovado).'
            : 'Passou o prazo de resposta desta conversa.');
    }
    if ($janela['estado'] === 'human_agent' && !empty($extra['automatica'])) {
        return $falha('Menu automático só sai dentro das 24 horas.');
    }

    // Limpa e normaliza as opções (1 a 10).
    $itens = [];
    foreach ($opcoes as $indice => $opcao) {
        $titulo = trim(mb_substr(crmLimparTexto((string) ($opcao['titulo'] ?? ''), 40), 0, 24));
        if ($titulo === '') {
            continue;
        }
        $id = trim((string) ($opcao['id'] ?? ''));
        if ($id === '') {
            $id = 'crm:botao:' . ($indice + 1);
        }
        $itens[] = [
            'id' => mb_substr($id, 0, 120),
            'titulo' => $titulo,
            'descricao' => trim(mb_substr(crmLimparTexto((string) ($opcao['descricao'] ?? ''), 100), 0, 72)),
        ];
        if (count($itens) >= 10) {
            break;
        }
    }
    if ($itens === []) {
        return $falha('Informe pelo menos uma opção de botão.');
    }

    $tituloLista = trim(mb_substr(crmLimparTexto((string) ($extra['titulo_lista'] ?? 'Ver opções'), 20), 0, 20));
    if ($tituloLista === '') {
        $tituloLista = 'Ver opções';
    }

    $humanAgent = $janela['estado'] === 'human_agent';
    crmUsarContaDaConversa($conversa);
    if ($conversa['canal'] === 'whatsapp') {
        $resultado = metaWaEnviarInterativo($conversa['contato_externo'], $texto, $itens, $tituloLista);
    } else {
        $resultado = metaPaginaEnviarQuickReplies($conversa['contato_externo'], $texto, $itens, $humanAgent);
    }

    // Guarda os botões no mesmo formato dos modelos, para exibir no balão e simular toque no modo de teste.
    $botoesSalvos = array_map(fn ($item) => [
        'tipo' => 'QUICK_REPLY',
        'texto' => $item['titulo'],
        'id' => $item['id'],
        'descricao' => $item['descricao'],
    ], $itens);

    $mensagemId = crmInserirMensagem($pdo, $conversa, [
        'direcao' => 'saida',
        'tipo' => 'menu',
        'corpo' => $texto,
        'meta_id' => $resultado['ok'] && !$resultado['simulado'] ? $resultado['id'] : null,
        'status' => $resultado['ok'] ? ($resultado['simulado'] ? 'simulada' : 'enviada') : 'falhou',
        'erro' => $resultado['erro'],
        'botoes' => json_encode($botoesSalvos, JSON_UNESCAPED_UNICODE),
        'human_agent' => $humanAgent,
        'automatica' => !empty($extra['automatica']),
        'autor_id' => $autor['id'] ?? null,
        'autor_nome' => $autor['nome'] ?? null,
    ]);

    Logger::audit('crm_menu_enviado', [
        'conversa_id' => (int) $conversa['id'],
        'canal' => $conversa['canal'],
        'opcoes' => count($itens),
        'ok' => $resultado['ok'],
        'automatica' => !empty($extra['automatica']),
    ]);

    return ['ok' => $resultado['ok'], 'erro' => $resultado['erro'], 'mensagem_id' => $mensagemId];
}

/** Envia o menu padrão configurado em Ajustes do CRM (com as variáveis preenchidas). */
function crmEnviarMenuPadrao(PDO $pdo, array $conversa, array $autor, bool $automatica = false): array
{
    $cliente = crmClienteDaConversa($pdo, $conversa);
    $contexto = crmContexto($conversa, $cliente, null, $autor);
    $texto = crmPreencherTexto(crmAjuste($pdo, 'menu_texto') ?: CRM_AJUSTES_PADRAO['menu_texto'], $contexto);
    $opcoes = array_map(fn ($op) => [
        'id' => 'crm:menu:' . $op['chave'],
        'titulo' => $op['titulo'],
        'descricao' => $op['descricao'],
    ], crmMenuOpcoes($pdo));

    return crmEnviarInterativo($pdo, $conversa, $texto, $opcoes, $autor, ['automatica' => $automatica]);
}

/**
 * Trata o toque do cliente numa opção do menu (payload "crm:menu:<chave>").
 * Responde com o texto configurado da opção; se chamar_equipe estiver marcado, mantém em Aguardando.
 */
function crmTratarMenu(PDO $pdo, array $conversa, string $payload): bool
{
    if (!preg_match('/^crm:menu:([a-z0-9_]{1,24})$/i', $payload, $m)) {
        return false;
    }

    $chave = strtolower($m[1]);
    $escolhida = null;
    foreach (crmMenuOpcoes($pdo) as $opcao) {
        if ($opcao['chave'] === $chave) {
            $escolhida = $opcao;
            break;
        }
    }
    if ($escolhida === null) {
        return false;
    }

    $cliente = crmClienteDaConversa($pdo, $conversa);
    $contexto = crmContexto($conversa, $cliente, null);
    $resposta = crmPreencherTexto($escolhida['resposta'], $contexto);
    $autorCrm = ['id' => null, 'nome' => CRM_AUTOR_AUTOMATICO];

    if ($resposta !== '') {
        crmEnviarTexto($pdo, crmBuscarConversa($pdo, (int) $conversa['id']) ?? $conversa, $resposta, $autorCrm, ['automatica' => true]);
    }
    if (!empty($escolhida['chamar_equipe'])) {
        crmMensagemSistema($pdo, $conversa, 'O cliente escolheu "' . $escolhida['titulo'] . '" no menu e pediu atendimento humano.');
    } else {
        crmMensagemSistema($pdo, $conversa, 'Menu automático respondeu à opção "' . $escolhida['titulo'] . '".');
    }

    return true;
}

/**
 * Menu automático de boas-vindas (desligado por padrão): manda uma vez a cada 12 h quando o cliente escreve
 * dentro do horário de atendimento e a conversa ainda não teve menu nem resposta humana recente.
 */
function crmMenuAutomatico(PDO $pdo, array $conversa, array $dados): bool
{
    if (crmAjuste($pdo, 'menu_auto') !== '1' || !empty($conversa['descadastrado'])) {
        return false;
    }

    // Se acabou de mandar aviso de fora do horário (menos de 5 min), não manda o menu junto.
    $ausenciaSeg = crmSegundosDesde($conversa['aviso_ausencia_em'] ?? null);
    if ($ausenciaSeg !== null && $ausenciaSeg < 300) {
        return false;
    }

    // Já mandou o menu nas últimas 12 h ou a equipe respondeu nas últimas 6 h? Não interrompe o atendimento.
    $menuSeg = crmSegundosDesde($conversa['menu_em'] ?? null);
    if ($menuSeg !== null && $menuSeg < 43200) {
        return false;
    }
    $equipeSeg = crmSegundosDesde($conversa['ultima_msg_equipe_em'] ?? null);
    if ($equipeSeg !== null && $equipeSeg < 21600) {
        return false;
    }

    $agora = crmAgora();
    $anterior = $conversa['menu_em'] ?? null;
    $marcar = $pdo->prepare('UPDATE crm_conversas SET menu_em = ? WHERE id = ? AND (menu_em IS NULL OR menu_em = ?)');
    $marcar->execute([$agora, $conversa['id'], $anterior]);
    if ($marcar->rowCount() === 0) {
        return false;
    }

    $resultado = crmEnviarMenuPadrao($pdo, $conversa, ['id' => null, 'nome' => CRM_AUTOR_AUTOMATICO], true);

    return $resultado['ok'];
}
