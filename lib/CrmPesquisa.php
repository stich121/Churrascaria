<?php
// Pesquisa de satisfação pós-visita (no dia seguinte à reserva).
// - Envio automático pelo cron (crmRodarAutomacoes) ou manual em Envios > Pesquisa de satisfação.
// - Usa modelo aprovado do WhatsApp com botões de resposta rápida (ex.: "Ótimo", "Bom", "Precisa melhorar").
// - Nota alta (4 ou 5): agradece e manda o link de avaliação do Google da churrascaria da reserva.
// - Nota baixa (1 a 3): pede desculpas, pergunta o que aconteceu, marca alerta para o gerente, envia aviso
//   push e guarda a próxima mensagem de texto do cliente como comentário da pesquisa.
// Não depende de sessão nem do auth.php (o webhook e o cron também usam).

const CRM_PESQUISA_NOTAS = [
    5 => 'Ótimo',
    4 => 'Bom',
    2 => 'Precisa melhorar',
];

function crmChavePesquisa(array $reserva): string
{
    return 'pesquisa:reserva:' . (int) $reserva['id'];
}

/**
 * Reservas de um dia (geralmente ontem) que podem receber pesquisa de satisfação:
 * status Reservado e sem registro de falta (pessoas_compareceram IS NULL ou > 0).
 */
function crmDestinosPesquisa(PDO $pdo, string $data, ?string $casa): array
{
    $sql = "SELECT * FROM reservas
            WHERE data_reserva = ? AND status_reserva = 'Reservado'
              AND (pessoas_compareceram IS NULL OR pessoas_compareceram > 0)";
    $parametros = [$data];
    if ($casa !== null) {
        $sql .= ' AND churrascaria = ?';
        $parametros[] = $casa;
    }
    $stmt = $pdo->prepare($sql . ' ORDER BY hora_reserva, nome_cliente');
    $stmt->execute($parametros);
    $reservas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $descadastrados = crmChavesDescadastradas($pdo);
    $conversas = crmConversasPorChave($pdo);
    $clientes = crmMapaClientesPorChave($pdo);
    $envios = crmEnviosPorChave($pdo, array_map('crmChavePesquisa', $reservas));

    $destinos = [];
    foreach ($reservas as $reserva) {
        $cliente = $clientes[crmChaveTelefone((string) $reserva['telefone'])] ?? null;
        $destinos[] = crmMontarDestino([
            'id' => (int) $reserva['id'],
            'chave' => crmChavePesquisa($reserva),
            'cliente_id' => $cliente !== null ? (int) $cliente['id'] : null,
            'reserva_id' => (int) $reserva['id'],
            'nome' => (string) $reserva['nome_cliente'],
            'reserva' => $reserva,
            'cliente' => $cliente,
            'aviso' => null,
            'contexto' => crmContexto(null, $cliente, $reserva),
        ], (string) $reserva['telefone'], $descadastrados, $conversas, $envios);
    }

    return $destinos;
}

/** Grava a pesquisa enviada em crm_pesquisas (uma por reserva). Chamado depois do envio sair. */
function crmRegistrarPesquisaEnviada(PDO $pdo, array $envio, array $conversa): void
{
    $reservaId = (int) ($envio['reserva_id'] ?? 0);
    if ($reservaId < 1) {
        return;
    }

    $reserva = historicoBuscarRegistro($pdo, 'reserva', $reservaId);
    $agora = crmAgora();
    $pdo->prepare(
        'INSERT INTO crm_pesquisas (reserva_id, conversa_id, nome, telefone, churrascaria, data_visita, enviada_em)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE conversa_id = VALUES(conversa_id), enviada_em = VALUES(enviada_em)'
    )->execute([
        $reservaId,
        (int) $conversa['id'],
        mb_substr((string) ($reserva['nome_cliente'] ?? $envio['nome'] ?? ''), 0, 100),
        mb_substr((string) ($reserva['telefone'] ?? $envio['telefone'] ?? ''), 0, 20),
        $reserva['churrascaria'] ?? null,
        $reserva['data_reserva'] ?? null,
        $agora,
    ]);
}

/** Interpreta o texto (e o índice) do botão da pesquisa: devolve ['nota' => 1..5, 'alta' => bool]. */
function crmClassificarPesquisa(string $textoBotao, int $indice): array
{
    $t = ' ' . crmNormalizarTexto($textoBotao) . ' ';

    // Nota explícita de 1 a 5 (ex.: "5 estrelas", "Nota 2", "1 - Ruim")
    if (preg_match('/\b([1-5])\b/', $t, $m)) {
        $n = (int) $m[1];

        return ['nota' => $n, 'alta' => $n >= 4];
    }
    // Negativas primeiro: "não gostei" e "não foi bom" contêm "gostei" e "bom".
    if (preg_match('/ (melhorar|ruim|pessim\w*|horrivel|nao (gostei|foi bom|foi boa|curti)|nada bom|reclam\w*|regular|mais ou menos|frac\w*|insatisfeit\w*) /', $t)) {
        return ['nota' => 2, 'alta' => false];
    }
    if (preg_match('/ (otim\w*|excelent\w*|adorei|maravilhos\w*|perfeit\w*|amei|sensacional|nota 10|muito bom) /', $t)) {
        return ['nota' => 5, 'alta' => true];
    }
    if (preg_match('/ (bom|boa|gostei|legal|satisfeit\w*|muito boa) /', $t)) {
        return ['nota' => 4, 'alta' => true];
    }

    // Fallback pela posição do botão (0 = melhor, 1 = bom, 2+ = precisa melhorar).
    if ($indice === 0) {
        return ['nota' => 5, 'alta' => true];
    }
    if ($indice === 1) {
        return ['nota' => 4, 'alta' => true];
    }

    return ['nota' => 2, 'alta' => false];
}

/** Link de avaliação do Google configurado para a churrascaria (ou o da casa padrão se só um existir). */
function crmPesquisaLinkGoogle(PDO $pdo, ?string $churrascaria): string
{
    $ajustes = crmAjustes($pdo);
    $ehCasarao = $churrascaria !== null && stripos($churrascaria, 'casar') !== false;
    $link = trim($ehCasarao ? $ajustes['pesquisa_link_casarao'] : $ajustes['pesquisa_link_pampulha']);
    if ($link !== '' && !preg_match('#^https?://#i', $link)) {
        return '';
    }

    return $link;
}

/**
 * Clique num botão da pesquisa de satisfação (payload "crm:pesquisa:<reserva_id>:<indice>").
 * Nota alta: manda o link do Google. Nota baixa: pede detalhes e gera alerta para o gerente.
 */
function crmTratarBotaoPesquisa(PDO $pdo, array $conversa, string $payload, string $textoBotao): bool
{
    if (!preg_match('/^crm:pesquisa:(\d{1,10}):(\d{1,2})$/', $payload, $m)) {
        return false;
    }

    $reservaId = (int) $m[1];
    $indice = (int) $m[2];
    $reserva = historicoBuscarRegistro($pdo, 'reserva', $reservaId);
    $textoBotao = trim($textoBotao) !== '' ? trim($textoBotao) : 'botão';

    if ($reserva === null || crmChaveTelefone((string) $reserva['telefone']) !== crmChaveTelefone((string) $conversa['contato_externo'])) {
        crmMensagemSistema($pdo, $conversa, 'O contato respondeu à pesquisa ("' . $textoBotao . '"), mas a reserva não foi encontrada.');

        return true;
    }

    $classificacao = crmClassificarPesquisa($textoBotao, $indice);
    $nota = $classificacao['nota'];
    $alta = $classificacao['alta'];
    $agora = crmAgora();

    // Evita responder duas vezes se o cliente clicar de novo no mesmo botão.
    $stmt = $pdo->prepare('SELECT id, respondida_em FROM crm_pesquisas WHERE reserva_id = ?');
    $stmt->execute([$reservaId]);
    $existente = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($existente && !empty($existente['respondida_em'])) {
        crmMensagemSistema($pdo, $conversa, 'O contato tocou novamente na pesquisa ("' . $textoBotao . '"). A resposta anterior já foi registrada.');

        return true;
    }

    if ($existente) {
        $pdo->prepare(
            'UPDATE crm_pesquisas SET conversa_id = ?, nota = ?, resposta = ?, alerta = ?, respondida_em = ? WHERE id = ?'
        )->execute([(int) $conversa['id'], $nota, mb_substr($textoBotao, 0, 60), $alta ? 0 : 1, $agora, (int) $existente['id']]);
        $pesquisaId = (int) $existente['id'];
    } else {
        $pdo->prepare(
            'INSERT INTO crm_pesquisas (reserva_id, conversa_id, nome, telefone, churrascaria, data_visita, nota, resposta, alerta, enviada_em, respondida_em)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $reservaId,
            (int) $conversa['id'],
            mb_substr((string) $reserva['nome_cliente'], 0, 100),
            mb_substr((string) $reserva['telefone'], 0, 20),
            $reserva['churrascaria'] ?? null,
            $reserva['data_reserva'] ?? null,
            $nota,
            mb_substr($textoBotao, 0, 60),
            $alta ? 0 : 1,
            $agora,
            $agora,
        ]);
        $pesquisaId = (int) $pdo->lastInsertId();
    }

    $autorCrm = ['id' => null, 'nome' => CRM_AUTOR_AUTOMATICO];
    $cliente = crmClienteDaConversa($pdo, $conversa);
    $contexto = crmContexto($conversa, $cliente, $reserva);
    $link = crmPesquisaLinkGoogle($pdo, $reserva['churrascaria'] ?? null);
    $contexto['link'] = $link;

    $ajustes = crmAjustes($pdo);
    if ($alta) {
        $modeloTexto = $link !== '' ? $ajustes['pesquisa_texto_alta'] : $ajustes['pesquisa_texto_sem_link'];
        $resposta = crmPreencherTexto($modeloTexto, $contexto);
        crmMensagemSistema($pdo, $conversa, 'Pesquisa de satisfação: o cliente avaliou como "' . $textoBotao . '" (nota ' . $nota . '/5).'
            . ($link !== '' ? ' Link de avaliação do Google enviado.' : ''));
        if ($resposta !== '') {
            crmEnviarTexto($pdo, crmBuscarConversa($pdo, (int) $conversa['id']) ?? $conversa, $resposta, $autorCrm, ['automatica' => true, 'reserva_id' => $reservaId]);
        }
        // Elogio já respondido: sai de "Aguardando" e "Não lidas".
        $pdo->prepare('UPDATE crm_conversas SET ultima_msg_equipe_em = ?, nao_lidas = 0 WHERE id = ?')->execute([crmAgora(), $conversa['id']]);
    } else {
        $resposta = crmPreencherTexto($ajustes['pesquisa_texto_baixa'], $contexto);
        crmMensagemSistema($pdo, $conversa, 'ATENÇÃO: nota baixa na pesquisa de satisfação ("' . $textoBotao . '", ' . $nota . '/5 — visita de '
            . crmDataCurta((string) $reserva['data_reserva']) . '). Alerta aberto para o gerente.');
        if ($resposta !== '') {
            crmEnviarTexto($pdo, crmBuscarConversa($pdo, (int) $conversa['id']) ?? $conversa, $resposta, $autorCrm, ['automatica' => true, 'reserva_id' => $reservaId]);
        }

        // Notificação push para o responsável configurado (ou todos com sino ligado).
        $gerenteId = (int) $ajustes['pesquisa_alerta_funcionario'];
        $inscricoes = crmPushInscricoes($pdo, $gerenteId > 0 ? $gerenteId : null);
        if ($inscricoes !== []) {
            try {
                crmPushEnviar($pdo, $inscricoes, [
                    'titulo' => 'Alerta de satisfação: ' . $reserva['nome_cliente'],
                    'corpo' => 'Avaliou como "' . $textoBotao . '" após visita em ' . crmDataCurta((string) $reserva['data_reserva'])
                        . ($reserva['churrascaria'] ? ' (' . $reserva['churrascaria'] . ')' : '') . '.',
                    'url' => 'crm.php?c=' . (int) $conversa['id'],
                    'tag' => 'crm-pesquisa-' . $pesquisaId,
                    'tipo' => 'transferencia',
                ]);
            } catch (Throwable $e) {
                Logger::error('CRM pesquisa: falha ao enviar push de alerta', ['action' => 'crm_pesquisa_push_erro', 'erro' => $e->getMessage()]);
            }
        }
    }

    Logger::audit('crm_pesquisa_respondida', ['pesquisa_id' => $pesquisaId, 'reserva_id' => $reservaId, 'nota' => $nota, 'alerta' => !$alta]);

    return true;
}

/**
 * Se o cliente respondeu com nota baixa nas últimas 24 h e ainda não deixou comentário,
 * guarda o texto recebido como comentário da pesquisa para o gerente ler.
 */
function crmPesquisaComentario(PDO $pdo, array $conversa, string $texto): bool
{
    $texto = crmLimparTexto($texto, 2000);
    if ($texto === '') {
        return false;
    }

    $limite = crmAgoraDt()->modify('-24 hours')->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare(
        "SELECT id, nome FROM crm_pesquisas
         WHERE conversa_id = ? AND alerta = 1 AND comentario IS NULL AND respondida_em >= ?
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([(int) $conversa['id'], $limite]);
    $pesquisa = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$pesquisa) {
        return false;
    }

    $pdo->prepare('UPDATE crm_pesquisas SET comentario = ? WHERE id = ?')->execute([$texto, (int) $pesquisa['id']]);
    crmMensagemSistema($pdo, $conversa, 'ATENÇÃO: comentário do cliente registrado no alerta de satisfação para o gerente.');

    return true;
}

/** Gerente marca um alerta de nota baixa como tratado (com anotação opcional). */
function crmPesquisaTratar(PDO $pdo, int $id, string $tratamento, array $autor): bool
{
    $stmt = $pdo->prepare('SELECT * FROM crm_pesquisas WHERE id = ?');
    $stmt->execute([$id]);
    $pesquisa = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$pesquisa) {
        return false;
    }

    $tratamento = crmLimparTexto($tratamento, 500);
    $pdo->prepare('UPDATE crm_pesquisas SET tratada_em = ?, tratada_por = ?, tratamento = ? WHERE id = ?')
        ->execute([crmAgora(), mb_substr((string) ($autor['nome'] ?? ''), 0, 100), $tratamento !== '' ? $tratamento : null, $id]);

    if (!empty($pesquisa['conversa_id'])) {
        $conversa = crmBuscarConversa($pdo, (int) $pesquisa['conversa_id']);
        if ($conversa !== null) {
            crmMensagemSistema($pdo, $conversa, ($autor['nome'] ?? 'Gerente') . ' marcou o alerta de satisfação como tratado'
                . ($tratamento !== '' ? ': ' . $tratamento : '') . '.');
        }
    }
    Logger::audit('crm_pesquisa_tratada', ['pesquisa_id' => $id]);

    return true;
}

/** Resumo de pesquisas de satisfação (últimos $dias dias, ou entre $de e $ate). */
function crmPesquisaResumo(PDO $pdo, ?string $casa = null, ?string $de = null, ?string $ate = null): array
{
    $where = ['1 = 1'];
    $parametros = [];
    if ($casa !== null) {
        $where[] = '(churrascaria = ? OR churrascaria IS NULL)';
        $parametros[] = $casa;
    }
    if ($de !== null) {
        $where[] = 'enviada_em >= ?';
        $parametros[] = $de;
    }
    if ($ate !== null) {
        $where[] = 'enviada_em < ?';
        $parametros[] = $ate;
    }

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) AS enviadas,
                COALESCE(SUM(respondida_em IS NOT NULL), 0) AS respondidas,
                AVG(nota) AS media,
                COALESCE(SUM(nota >= 4), 0) AS altas,
                COALESCE(SUM(alerta = 1), 0) AS baixas,
                COALESCE(SUM(alerta = 1 AND tratada_em IS NULL), 0) AS alertas_abertos
         FROM crm_pesquisas WHERE ' . implode(' AND ', $where)
    );
    $stmt->execute($parametros);
    $linha = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    return [
        'enviadas' => (int) ($linha['enviadas'] ?? 0),
        'respondidas' => (int) ($linha['respondidas'] ?? 0),
        'media' => $linha['media'] !== null ? round((float) $linha['media'], 1) : null,
        'altas' => (int) ($linha['altas'] ?? 0),
        'baixas' => (int) ($linha['baixas'] ?? 0),
        'alertas_abertos' => (int) ($linha['alertas_abertos'] ?? 0),
    ];
}

/** Lista de pesquisas (alertas abertos primeiro, depois as mais recentes). */
function crmPesquisaListar(PDO $pdo, array $filtros = [], int $limite = 100): array
{
    $where = ['1 = 1'];
    $parametros = [];
    if (!empty($filtros['casa'])) {
        $where[] = '(churrascaria = ? OR churrascaria IS NULL)';
        $parametros[] = $filtros['casa'];
    }
    if (($filtros['filtro'] ?? '') === 'alertas') {
        $where[] = 'alerta = 1 AND tratada_em IS NULL';
    } elseif (($filtros['filtro'] ?? '') === 'respondidas') {
        $where[] = 'respondida_em IS NOT NULL';
    } elseif (($filtros['filtro'] ?? '') === 'baixas') {
        $where[] = 'alerta = 1';
    }

    $stmt = $pdo->prepare(
        'SELECT * FROM crm_pesquisas WHERE ' . implode(' AND ', $where)
        . ' ORDER BY (alerta = 1 AND tratada_em IS NULL) DESC, COALESCE(respondida_em, enviada_em) DESC, id DESC LIMIT ' . (int) $limite
    );
    $stmt->execute($parametros);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Última pesquisa da conversa (para exibir na ficha do cliente). */
function crmPesquisaDaConversa(PDO $pdo, int $conversaId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM crm_pesquisas WHERE conversa_id = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$conversaId]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}
