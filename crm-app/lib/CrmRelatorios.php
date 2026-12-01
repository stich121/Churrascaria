<?php
// Relatórios do CRM (crm-relatorios.php) e registro de vendas/perdas das conversas.
// Tudo é calculado das mensagens já gravadas (crm_mensagens), sem tabela de resumo:
// - resposta = mensagem enviada por uma pessoa (pelo CRM ou pelo celular/caixa da Meta), sem contar
//   mensagens automáticas, envios em lote e as que falharam;
// - tempo de resposta = da primeira mensagem do cliente ainda sem resposta até a resposta seguinte;
//   "no horário" desconta o tempo em que a casa estava fechada (horário de atendimento das Configurações);
// - atendimento = cliente escreve depois de 12 h sem mensagem na conversa (ou pela primeira vez);
// - tempo ativo = soma dos trechos em que a pessoa mandou mensagens/notas com menos de 10 min entre elas;
// - venda = resultado "ganha" registrado na ficha da conversa; a reserva criada pelo CRM vira venda sozinha
//   e deixa de contar se a reserva for cancelada. O valor é o da reserva (quando preenchido) ou o informado.

const CRM_TIPOS_VENDA = [
    'reserva' => 'Reserva',
    'evento' => 'Evento / confraternização',
    'orcamento' => 'Orçamento aprovado',
    'outro' => 'Outra venda',
];

const CRM_MOTIVOS_PERDA = [
    'preco' => 'Preço',
    'lotado' => 'Sem vaga na data',
    'sem_resposta' => 'Cliente parou de responder',
    'desistiu' => 'Desistiu',
    'concorrente' => 'Foi para outro lugar',
    'outro' => 'Outro motivo',
];

const CRM_REL_NOVO_ATENDIMENTO = 43200; // 12 h sem mensagem: o próximo contato do cliente é um atendimento novo
const CRM_REL_SESSAO_ATIVA = 600;       // 10 min entre mensagens da mesma pessoa = mesmo trecho de trabalho
const CRM_REL_META_RESPOSTA = 900;      // meta de resposta: 15 min
const CRM_REL_RAPIDA = 300;             // resposta rápida: até 5 min
const CRM_REL_CONTEXTO_DIAS = 7;        // mensagens anteriores ao período lidas só para achar a espera em aberto
const CRM_REL_MAX_DIAS = 400;

const CRM_ATENDENTE_CELULAR = 'celular';
const CRM_ATENDENTE_ROTULO_CELULAR = 'Fora do CRM (celular / caixa da Meta)';

// ── Atividades (assumir, encerrar, reabrir) ──────────────────────────────────────

function crmRegistrarAtividade(PDO $pdo, int $conversaId, string $tipo, array $autor): void
{
    $pdo->prepare('INSERT INTO crm_atividades (conversa_id, tipo, funcionario_id, funcionario_nome, criado_em) VALUES (?, ?, ?, ?, ?)')
        ->execute([$conversaId, $tipo, $autor['id'] ?? null, mb_substr((string) ($autor['nome'] ?? ''), 0, 100), crmAgora()]);
}

// ── Vendas e perdas ─────────────────────────────────────────────────────────────

/**
 * Registra o resultado de uma conversa. $dados: resultado (ganha|perdida), tipo, descricao, valor, pessoas, motivo.
 * Devolve ['ok' => bool, 'erro' => ?string, 'id' => ?int].
 */
function crmRegistrarVenda(PDO $pdo, array $conversa, array $dados, array $autor): array
{
    $resultado = ($dados['resultado'] ?? '') === 'perdida' ? 'perdida' : 'ganha';
    $tipo = array_key_exists($dados['tipo'] ?? '', CRM_TIPOS_VENDA) ? $dados['tipo'] : 'outro';
    $motivo = array_key_exists($dados['motivo'] ?? '', CRM_MOTIVOS_PERDA) ? $dados['motivo'] : null;
    $descricao = trim(mb_substr(crmLimparTexto((string) ($dados['descricao'] ?? ''), 200), 0, 200));
    $valor = crmValorBr((string) ($dados['valor'] ?? '0'));
    $pessoas = (int) ($dados['pessoas'] ?? 0);

    if ($valor < 0 || $valor > 9999999) {
        return ['ok' => false, 'erro' => 'Valor inválido.', 'id' => null];
    }
    if ($pessoas < 0 || $pessoas > 5000) {
        return ['ok' => false, 'erro' => 'Número de pessoas inválido.', 'id' => null];
    }
    if ($resultado === 'perdida' && $motivo === null) {
        return ['ok' => false, 'erro' => 'Escolha o motivo da perda.', 'id' => null];
    }
    if ($resultado === 'ganha' && $valor <= 0 && $descricao === '') {
        return ['ok' => false, 'erro' => 'Informe o valor ou uma descrição da venda.', 'id' => null];
    }

    $casa = $dados['churrascaria'] ?? null;
    $casa = is_string($casa) && in_array($casa, CHURRASCARIAS_RESERVA, true) ? $casa : null;

    $pdo->prepare(
        'INSERT INTO crm_vendas (conversa_id, resultado, tipo, descricao, valor, pessoas, motivo, churrascaria, reserva_id, automatica,
            funcionario_id, funcionario_nome, criado_em)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, 0, ?, ?, ?)'
    )->execute([
        $conversa['id'],
        $resultado,
        $resultado === 'ganha' ? $tipo : null,
        $descricao !== '' ? $descricao : null,
        $resultado === 'ganha' ? $valor : 0,
        $pessoas > 0 ? $pessoas : null,
        $resultado === 'perdida' ? $motivo : null,
        $casa,
        $autor['id'] ?? null,
        mb_substr((string) ($autor['nome'] ?? ''), 0, 100),
        crmAgora(),
    ]);

    return ['ok' => true, 'erro' => null, 'id' => (int) $pdo->lastInsertId()];
}

/** A reserva criada pela conversa vira venda (uma vez só por reserva). */
function crmVendaDaReserva(PDO $pdo, array $conversa, array $reserva, array $autor): void
{
    $pdo->prepare(
        "INSERT IGNORE INTO crm_vendas (conversa_id, resultado, tipo, descricao, valor, pessoas, motivo, churrascaria, reserva_id, automatica,
            funcionario_id, funcionario_nome, criado_em)
         VALUES (?, 'ganha', 'reserva', ?, ?, ?, NULL, ?, ?, 1, ?, ?, ?)"
    )->execute([
        $conversa['id'],
        mb_substr(crmTextoReserva($reserva), 0, 200),
        (float) ($reserva['valor'] ?? 0),
        (int) ($reserva['pessoas'] ?? 0) ?: null,
        (string) ($reserva['churrascaria'] ?? '') ?: null,
        (int) $reserva['id'],
        $autor['id'] ?? null,
        mb_substr((string) ($autor['nome'] ?? ''), 0, 100),
        crmAgora(),
    ]);
}

/** Vendas e perdas da conversa, com a situação atual da reserva ligada (mais recentes primeiro). */
function crmVendasDaConversa(PDO $pdo, int $conversaId): array
{
    $stmt = $pdo->prepare(
        'SELECT v.*, r.status_reserva, r.valor AS reserva_valor, r.data_reserva
         FROM crm_vendas v LEFT JOIN reservas r ON r.id = v.reserva_id
         WHERE v.conversa_id = ? ORDER BY v.criado_em DESC, v.id DESC'
    );
    $stmt->execute([$conversaId]);

    return array_map('crmVendaCalculada', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Acrescenta valor_final (o da reserva, se preenchido) e cancelada (reserva cancelada depois). */
function crmVendaCalculada(array $venda): array
{
    $valorReserva = isset($venda['reserva_valor']) ? (float) $venda['reserva_valor'] : 0.0;
    $venda['valor_final'] = $venda['reserva_id'] !== null && $valorReserva > 0 ? $valorReserva : (float) $venda['valor'];
    // Reserva cancelada (ou apagada) depois: a venda deixa de contar.
    $venda['cancelada'] = $venda['reserva_id'] !== null && ($venda['status_reserva'] ?? null) !== 'Reservado';

    return $venda;
}

// ── Período ─────────────────────────────────────────────────────────────────────

const CRM_REL_PERIODOS = [
    'hoje' => 'Hoje',
    'ontem' => 'Ontem',
    '7dias' => 'Últimos 7 dias',
    '30dias' => 'Últimos 30 dias',
    'mes' => 'Este mês',
    'mes_passado' => 'Mês passado',
    'personalizado' => 'Escolher datas',
];

/**
 * Datas do período (de e ate inclusive, Y-m-d) a partir da escolha da tela.
 * Devolve ['chave', 'de', 'ate', 'inicio' (Y-m-d H:i:s), 'fim' (exclusivo), 'dias', 'rotulo'].
 */
function crmRelPeriodo(string $chave, ?string $de = null, ?string $ate = null): array
{
    $fuso = new DateTimeZone(CRM_FUSO);
    $hoje = new DateTimeImmutable('today', $fuso);
    $chave = array_key_exists($chave, CRM_REL_PERIODOS) ? $chave : '7dias';

    $valida = function (?string $data) use ($fuso): ?DateTimeImmutable {
        $dt = is_string($data) ? DateTimeImmutable::createFromFormat('!Y-m-d', $data, $fuso) : false;

        return $dt && $dt->format('Y-m-d') === $data ? $dt : null;
    };

    switch ($chave) {
        case 'hoje': [$inicio, $fimDia] = [$hoje, $hoje]; break;
        case 'ontem': [$inicio, $fimDia] = [$hoje->modify('-1 day'), $hoje->modify('-1 day')]; break;
        case '30dias': [$inicio, $fimDia] = [$hoje->modify('-29 days'), $hoje]; break;
        case 'mes': [$inicio, $fimDia] = [$hoje->modify('first day of this month'), $hoje]; break;
        case 'mes_passado': [$inicio, $fimDia] = [$hoje->modify('first day of last month'), $hoje->modify('last day of last month')]; break;
        case 'personalizado':
            $inicio = $valida($de) ?? $hoje->modify('-6 days');
            $fimDia = $valida($ate) ?? $hoje;
            if ($fimDia < $inicio) {
                [$inicio, $fimDia] = [$fimDia, $inicio];
            }
            if ($inicio->diff($fimDia)->days >= CRM_REL_MAX_DIAS) {
                $inicio = $fimDia->modify('-' . (CRM_REL_MAX_DIAS - 1) . ' days');
            }
            break;
        default: [$inicio, $fimDia] = [$hoje->modify('-6 days'), $hoje];
    }

    $dias = $inicio->diff($fimDia)->days + 1;
    $rotulo = $dias === 1 ? $inicio->format('d/m/Y') : $inicio->format('d/m/Y') . ' a ' . $fimDia->format('d/m/Y');

    return [
        'chave' => $chave,
        'de' => $inicio->format('Y-m-d'),
        'ate' => $fimDia->format('Y-m-d'),
        'inicio' => $inicio->format('Y-m-d 00:00:00'),
        'fim' => $fimDia->modify('+1 day')->format('Y-m-d 00:00:00'),
        'dias' => $dias,
        'rotulo' => $rotulo,
    ];
}

/** Período do mesmo tamanho, logo antes (para comparar). */
function crmRelPeriodoAnterior(array $periodo): array
{
    $fuso = new DateTimeZone(CRM_FUSO);
    $ate = (new DateTimeImmutable($periodo['de'], $fuso))->modify('-1 day');
    $de = $ate->modify('-' . ($periodo['dias'] - 1) . ' days');

    return crmRelPeriodo('personalizado', $de->format('Y-m-d'), $ate->format('Y-m-d'));
}

// ── Tempo no horário de atendimento ─────────────────────────────────────────────

/** Segundos entre $de e $ate (timestamps) que caem dentro do horário de atendimento. */
function crmSegundosUteis(array $horarios, int $de, int $ate): int
{
    if ($ate <= $de) {
        return 0;
    }
    static $cache = [];
    $fuso = new DateTimeZone(CRM_FUSO);
    $dia = (new DateTimeImmutable('@' . $de))->setTimezone($fuso)->setTime(0, 0)->modify('-1 day');
    $total = 0;

    for ($i = 0; $i < 62; $i++, $dia = $dia->modify('+1 day')) {
        $inicioDia = $dia->getTimestamp();
        if ($inicioDia > $ate) {
            break;
        }
        $horario = $horarios[(int) $dia->format('w')];
        if (!$horario['aberto']) {
            continue;
        }
        $chave = $dia->format('Y-m-d');
        if (!isset($cache[$chave])) {
            $abre = $dia->setTime(...array_map('intval', explode(':', $horario['de'])));
            $fecha = $dia->setTime(...array_map('intval', explode(':', $horario['ate'])));
            if ($fecha <= $abre) {
                $fecha = $fecha->modify('+1 day'); // passa da meia-noite
            }
            $cache[$chave] = [$abre->getTimestamp(), $fecha->getTimestamp()];
        }
        [$abre, $fecha] = $cache[$chave];
        $total += max(0, min($ate, $fecha) - max($de, $abre));
    }

    // Espera maior que 2 meses: o resto conta inteiro (não acontece na prática).
    return $total;
}

// ── Cálculo do relatório ────────────────────────────────────────────────────────

function crmRelNovaPessoa(string $nome): array
{
    return [
        'nome' => $nome,
        'mensagens' => 0,
        'respostas' => 0,
        'conversas' => [],
        'espera_real' => [],
        'espera_util' => [],
        'primeiras' => 0,
        'primeira_util' => [],
        'na_meta' => 0,
        'rapidas' => 0,
        'momentos' => [],
        'tempo_ativo' => 0,
        'atendimentos' => 0,
        'duracao' => [],
        'encerradas' => 0,
        'assumidas' => 0,
        'vendas' => 0,
        'valor' => 0.0,
        'pessoas' => 0,
        'perdidas' => 0,
    ];
}

function crmRelNovoDia(): array
{
    return ['recebidas' => 0, 'respostas' => 0, 'automaticas' => 0, 'lote' => 0, 'contatos' => [], 'atendidos' => [],
        'novos' => 0, 'atendimentos' => 0, 'espera_util' => [], 'vendas' => 0, 'valor' => 0.0, 'pessoas' => 0];
}

function crmRelMedia(array $valores): ?float
{
    return $valores === [] ? null : array_sum($valores) / count($valores);
}

function crmRelMediana(array $valores): ?float
{
    if ($valores === []) {
        return null;
    }
    sort($valores);
    $meio = intdiv(count($valores), 2);

    return count($valores) % 2 ? (float) $valores[$meio] : ($valores[$meio - 1] + $valores[$meio]) / 2;
}

/** Soma os trechos de trabalho (mensagens com menos de 10 min entre si); cada trecho conta ao menos 1 min. */
function crmRelTempoAtivo(array $momentos): int
{
    if ($momentos === []) {
        return 0;
    }
    sort($momentos);
    $total = 0;
    $inicio = $anterior = $momentos[0];
    foreach (array_slice($momentos, 1) as $momento) {
        if ($momento - $anterior > CRM_REL_SESSAO_ATIVA) {
            $total += max(60, $anterior - $inicio + 60);
            $inicio = $momento;
        }
        $anterior = $momento;
    }

    return $total + max(60, $anterior - $inicio + 60);
}

/**
 * Relatório completo do período. $filtros: canal ('' = todos), atendente ('' = todos, id do funcionário
 * ou 'celular'), casa (?string, só para vendas e reservas). Os números "do período" contam o que aconteceu
 * entre $periodo['inicio'] e $periodo['fim'].
 */
function crmRelatorio(PDO $pdo, array $periodo, array $filtros = []): array
{
    $canal = (string) ($filtros['canal'] ?? '');
    $atendente = (string) ($filtros['atendente'] ?? '');
    $casa = $filtros['casa'] ?? null;
    $horarios = crmHorarios($pdo);
    $fuso = new DateTimeZone(CRM_FUSO);
    $tsInicio = (new DateTimeImmutable($periodo['inicio'], $fuso))->getTimestamp();
    $tsFim = (new DateTimeImmutable($periodo['fim'], $fuso))->getTimestamp();
    $tsAgora = time();
    $contexto = (new DateTimeImmutable($periodo['inicio'], $fuso))->modify('-' . CRM_REL_CONTEXTO_DIAS . ' days')->format('Y-m-d H:i:s');

    $noPeriodo = fn (int $ts): bool => $ts >= $tsInicio && $ts < $tsFim;
    $chavePessoa = function (array $m): string {
        if (!empty($m['fora_do_sistema'])) {
            return CRM_ATENDENTE_CELULAR;
        }

        return $m['autor_id'] !== null ? (string) (int) $m['autor_id'] : 'sem_nome';
    };
    $passaAtendente = fn (string $chave): bool => $atendente === '' || $atendente === $chave;

    // Dias do período (para o gráfico e a tabela por dia, inclusive os dias sem nada).
    $dias = [];
    $dia = new DateTimeImmutable($periodo['de'], $fuso);
    for ($i = 0; $i < $periodo['dias']; $i++, $dia = $dia->modify('+1 day')) {
        $dias[$dia->format('Y-m-d')] = crmRelNovoDia();
    }

    $canais = [];
    foreach (array_keys(CRM_CANAIS) as $c) {
        $canais[$c] = ['recebidas' => 0, 'respostas' => 0, 'contatos' => [], 'atendidos' => [], 'espera_util' => [], 'vendas' => 0, 'valor' => 0.0];
    }

    $pessoas = [];
    $mapaHoras = array_fill(0, 7, array_fill(0, 24, 0));       // mensagens recebidas por dia da semana × hora
    $esperaHora = array_fill(0, 24, []);                         // espera (no horário) pela hora em que o cliente escreveu
    $atendimentos = [];
    $esperasReal = $esperasUtil = $primeirasUtil = $primeirasReal = [];
    $tot = ['recebidas' => 0, 'respostas' => 0, 'automaticas' => 0, 'lote' => 0, 'modelos' => 0, 'midias_recebidas' => 0,
        'na_meta' => 0, 'rapidas' => 0, 'fora_horario' => 0];
    $contatos = $atendidos = [];

    // Conversas com movimento no período.
    $sqlCanal = $canal !== '' ? ' AND c.canal = ' . $pdo->quote($canal) : '';
    $stmt = $pdo->prepare(
        "SELECT DISTINCT m.conversa_id FROM crm_mensagens m JOIN crm_conversas c ON c.id = m.conversa_id
         WHERE m.criado_em >= ? AND m.criado_em < ? AND m.direcao IN ('entrada', 'saida', 'interna')$sqlCanal"
    );
    $stmt->execute([$periodo['inicio'], $periodo['fim']]);
    $idsConversas = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    $infoConversas = [];
    if ($idsConversas !== []) {
        foreach (array_chunk($idsConversas, 500) as $lote) {
            $marcas = implode(',', array_fill(0, count($lote), '?'));
            $s = $pdo->prepare("SELECT id, canal, nome_contato, usuario_social, contato_externo, telefone, cliente_id, criado_em FROM crm_conversas WHERE id IN ($marcas)");
            $s->execute($lote);
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $infoConversas[(int) $c['id']] = $c;
            }
        }
    }

    // Mensagens que saíram em envios em lote (lembrete, parabéns, campanha): não são resposta.
    $lote = [];
    $s = $pdo->prepare('SELECT mensagem_id FROM crm_envios WHERE mensagem_id IS NOT NULL AND criado_em >= ?');
    $s->execute([$contexto]);
    foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $lote[(int) $id] = true;
    }

    // Lê as mensagens conversa por conversa (em blocos), em ordem de chegada.
    foreach (array_chunk($idsConversas, 300) as $bloco) {
        $marcas = implode(',', array_fill(0, count($bloco), '?'));
        $s = $pdo->prepare(
            "SELECT id, conversa_id, direcao, tipo, status, automatica, fora_do_sistema, autor_id, autor_nome, criado_em
             FROM crm_mensagens
             WHERE conversa_id IN ($marcas) AND criado_em >= ? AND criado_em < ?
               AND (direcao IN ('entrada', 'saida') OR (direcao = 'interna' AND tipo = 'nota'))
             ORDER BY conversa_id, criado_em, id"
        );
        $s->execute(array_merge($bloco, [$contexto, $periodo['fim']]));

        $atual = null;
        $estado = null;
        $fecharConversa = function () use (&$estado, &$atendimentos) {
            if ($estado !== null && $estado['atendimento'] !== null) {
                $atendimentos[] = $estado['atendimento'];
            }
        };

        while ($m = $s->fetch(PDO::FETCH_ASSOC)) {
            $conversaId = (int) $m['conversa_id'];
            if ($conversaId !== $atual) {
                $fecharConversa();
                $atual = $conversaId;
                $estado = ['esperando' => null, 'ultima' => null, 'atendimento' => null];
            }
            $info = $infoConversas[$conversaId] ?? ['canal' => 'whatsapp'];
            $canalMsg = (string) $info['canal'];
            $ts = (new DateTimeImmutable($m['criado_em'], $fuso))->getTimestamp();
            $dentro = $noPeriodo($ts);
            $diaMsg = substr($m['criado_em'], 0, 10);

            // Nota interna: só conta como tempo ativo de quem escreveu.
            if ($m['direcao'] === 'interna') {
                if ($dentro && $m['autor_id'] !== null) {
                    $chave = (string) (int) $m['autor_id'];
                    $pessoas[$chave] ??= crmRelNovaPessoa((string) $m['autor_nome']);
                    $pessoas[$chave]['momentos'][] = $ts;
                }
                continue;
            }

            if ($m['direcao'] === 'entrada') {
                $novo = $estado['atendimento'] === null || $estado['ultima'] === null || $ts - $estado['ultima'] >= CRM_REL_NOVO_ATENDIMENTO;
                if ($novo) {
                    if ($estado['atendimento'] !== null) {
                        $atendimentos[] = $estado['atendimento'];
                    }
                    $estado['atendimento'] = [
                        'conversa_id' => $conversaId, 'canal' => $canalMsg, 'inicio' => $ts, 'fim' => $ts, 'no_periodo' => $dentro,
                        'primeira_em' => null, 'primeira_autor' => null, 'primeira_real' => null, 'primeira_util' => null,
                        'entrada' => 0, 'saida' => 0, 'autores' => [],
                    ];
                }
                $estado['atendimento']['entrada']++;
                $estado['atendimento']['fim'] = $ts;
                if ($estado['esperando'] === null) {
                    $estado['esperando'] = $ts;
                }
                $estado['ultima'] = $ts;

                if ($dentro) {
                    $tot['recebidas']++;
                    if ($m['tipo'] === 'midia') {
                        $tot['midias_recebidas']++;
                    }
                    $contatos[$conversaId] = true;
                    $canais[$canalMsg]['recebidas']++;
                    $canais[$canalMsg]['contatos'][$conversaId] = true;
                    if (isset($dias[$diaMsg])) {
                        $dias[$diaMsg]['recebidas']++;
                        $dias[$diaMsg]['contatos'][$conversaId] = true;
                    }
                    $quando = (new DateTimeImmutable('@' . $ts))->setTimezone($fuso);
                    $mapaHoras[(int) $quando->format('w')][(int) $quando->format('G')]++;
                    if (!crmAbertoEm($horarios, new DateTime($m['criado_em'], $fuso))) {
                        $tot['fora_horario']++;
                    }
                }
                continue;
            }

            // Saída.
            if ($m['status'] === 'falhou') {
                continue;
            }
            $estado['ultima'] = $ts;
            if ($estado['atendimento'] !== null && $ts - $estado['atendimento']['fim'] < CRM_REL_NOVO_ATENDIMENTO) {
                $estado['atendimento']['fim'] = $ts;
            }

            if (!empty($m['automatica'])) {
                if ($dentro) {
                    $tot['automaticas']++;
                    if (isset($dias[$diaMsg])) {
                        $dias[$diaMsg]['automaticas']++;
                    }
                }
                continue;
            }
            if (isset($lote[(int) $m['id']])) {
                if ($dentro) {
                    $tot['lote']++;
                    if (isset($dias[$diaMsg])) {
                        $dias[$diaMsg]['lote']++;
                    }
                }
                continue;
            }

            // Resposta de uma pessoa.
            $chave = $chavePessoa($m);
            $nome = $chave === CRM_ATENDENTE_CELULAR ? CRM_ATENDENTE_ROTULO_CELULAR : ((string) $m['autor_nome'] !== '' ? (string) $m['autor_nome'] : 'Sem nome');
            if ($estado['atendimento'] !== null) {
                $estado['atendimento']['saida']++;
                $estado['atendimento']['autores'][$chave] = ($estado['atendimento']['autores'][$chave] ?? 0) + 1;
            }

            $esperaReal = $esperaUtil = null;
            if ($estado['esperando'] !== null) {
                $esperaReal = $ts - $estado['esperando'];
                $esperaUtil = crmSegundosUteis($horarios, $estado['esperando'], $ts);
                $horaPedido = (int) (new DateTimeImmutable('@' . $estado['esperando']))->setTimezone($fuso)->format('G');
                $estado['esperando'] = null;
            }
            $primeira = $estado['atendimento'] !== null && $estado['atendimento']['primeira_em'] === null;
            if ($primeira) {
                $estado['atendimento']['primeira_em'] = $ts;
                $estado['atendimento']['primeira_autor'] = $chave;
                $estado['atendimento']['primeira_real'] = $ts - $estado['atendimento']['inicio'];
                $estado['atendimento']['primeira_util'] = crmSegundosUteis($horarios, $estado['atendimento']['inicio'], $ts);
            }

            if (!$dentro) {
                continue;
            }
            if ($m['tipo'] === 'template') {
                $tot['modelos']++;
            }
            $pessoas[$chave] ??= crmRelNovaPessoa($nome);
            $p = &$pessoas[$chave];
            $p['mensagens']++;
            $p['conversas'][$conversaId] = true;
            if ($chave !== CRM_ATENDENTE_CELULAR) {
                $p['momentos'][] = $ts;
            }
            if ($esperaReal !== null) {
                $p['respostas']++;
                $p['espera_real'][] = $esperaReal;
                $p['espera_util'][] = $esperaUtil;
                $p['na_meta'] += $esperaUtil <= CRM_REL_META_RESPOSTA ? 1 : 0;
                $p['rapidas'] += $esperaUtil <= CRM_REL_RAPIDA ? 1 : 0;
            }
            if ($primeira && $estado['atendimento']['no_periodo']) {
                $p['primeiras']++;
                $p['primeira_util'][] = $estado['atendimento']['primeira_util'];
            }
            unset($p);

            if (!$passaAtendente($chave)) {
                continue;
            }
            $tot['respostas']++;
            $atendidos[$conversaId] = true;
            $canais[$canalMsg]['respostas']++;
            $canais[$canalMsg]['atendidos'][$conversaId] = true;
            if (isset($dias[$diaMsg])) {
                $dias[$diaMsg]['respostas']++;
                $dias[$diaMsg]['atendidos'][$conversaId] = true;
            }
            if ($esperaReal !== null) {
                $esperasReal[] = $esperaReal;
                $esperasUtil[] = $esperaUtil;
                $canais[$canalMsg]['espera_util'][] = $esperaUtil;
                $esperaHora[$horaPedido][] = $esperaUtil;
                if (isset($dias[$diaMsg])) {
                    $dias[$diaMsg]['espera_util'][] = $esperaUtil;
                }
                $tot['na_meta'] += $esperaUtil <= CRM_REL_META_RESPOSTA ? 1 : 0;
                $tot['rapidas'] += $esperaUtil <= CRM_REL_RAPIDA ? 1 : 0;
            }
            if ($primeira && $estado['atendimento']['no_periodo']) {
                $primeirasUtil[] = $estado['atendimento']['primeira_util'];
                $primeirasReal[] = $estado['atendimento']['primeira_real'];
            }
        }
        $fecharConversa();
        $estado = null;
    }

    // Atendimentos que começaram no período.
    $listaAtendimentos = [];
    $semResposta = 0;
    foreach ($atendimentos as $a) {
        if (!$a['no_periodo']) {
            continue;
        }
        $principal = null;
        if ($a['autores'] !== []) {
            arsort($a['autores']);
            $principal = (string) array_key_first($a['autores']);
        }
        if ($atendente !== '' && $principal !== $atendente && $a['primeira_autor'] !== $atendente) {
            continue;
        }
        $diaInicio = (new DateTimeImmutable('@' . $a['inicio']))->setTimezone($fuso)->format('Y-m-d');
        if (isset($dias[$diaInicio])) {
            $dias[$diaInicio]['atendimentos']++;
        }
        if ($a['primeira_em'] === null) {
            $semResposta++;
        } elseif ($principal !== null && isset($pessoas[$principal])) {
            $pessoas[$principal]['atendimentos']++;
            $pessoas[$principal]['duracao'][] = $a['fim'] - $a['inicio'];
        }
        $a['principal'] = $principal;
        $listaAtendimentos[] = $a;
    }

    // Conversas novas (primeiro contato) no período.
    $s = $pdo->prepare('SELECT DATE(c.criado_em) AS dia, COUNT(*) FROM crm_conversas c WHERE c.criado_em >= ? AND c.criado_em < ?' . $sqlCanal . ' GROUP BY DATE(c.criado_em)');
    $s->execute([$periodo['inicio'], $periodo['fim']]);
    $novos = 0;
    foreach ($s->fetchAll(PDO::FETCH_NUM) as [$diaNovo, $quantos]) {
        $novos += (int) $quantos;
        if (isset($dias[$diaNovo])) {
            $dias[$diaNovo]['novos'] = (int) $quantos;
        }
    }

    // Assumidas e encerradas por pessoa.
    $s = $pdo->prepare(
        "SELECT a.funcionario_id, a.funcionario_nome, a.tipo, COUNT(*) AS total FROM crm_atividades a JOIN crm_conversas c ON c.id = a.conversa_id
         WHERE a.criado_em >= ? AND a.criado_em < ? AND a.tipo IN ('assumiu', 'encerrou')$sqlCanal
         GROUP BY a.funcionario_id, a.funcionario_nome, a.tipo"
    );
    $s->execute([$periodo['inicio'], $periodo['fim']]);
    $encerradas = 0;
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $chave = $linha['funcionario_id'] !== null ? (string) (int) $linha['funcionario_id'] : 'sem_nome';
        $pessoas[$chave] ??= crmRelNovaPessoa((string) $linha['funcionario_nome']);
        $pessoas[$chave][$linha['tipo'] === 'encerrou' ? 'encerradas' : 'assumidas'] += (int) $linha['total'];
        if ($linha['tipo'] === 'encerrou' && $passaAtendente($chave)) {
            $encerradas += (int) $linha['total'];
        }
    }

    // Vendas e perdas.
    $vendas = crmRelVendas($pdo, $periodo, $canal, $casa);
    $totVendas = ['ganhas' => 0, 'valor' => 0.0, 'pessoas' => 0, 'canceladas' => 0, 'perdidas' => 0, 'por_tipo' => [], 'por_motivo' => [], 'por_casa' => []];
    $listaVendas = [];
    foreach ($vendas as $venda) {
        $chave = $venda['funcionario_id'] !== null ? (string) (int) $venda['funcionario_id'] : 'sem_nome';
        $pessoas[$chave] ??= crmRelNovaPessoa((string) $venda['funcionario_nome']);
        if ($venda['resultado'] === 'perdida') {
            $pessoas[$chave]['perdidas']++;
        } elseif (!$venda['cancelada']) {
            $pessoas[$chave]['vendas']++;
            $pessoas[$chave]['valor'] += $venda['valor_final'];
            $pessoas[$chave]['pessoas'] += (int) $venda['pessoas'];
        }
        if (!$passaAtendente($chave)) {
            continue;
        }
        $listaVendas[] = $venda;
        if ($venda['resultado'] === 'perdida') {
            $totVendas['perdidas']++;
            $motivo = CRM_MOTIVOS_PERDA[$venda['motivo']] ?? 'Outro motivo';
            $totVendas['por_motivo'][$motivo] = ($totVendas['por_motivo'][$motivo] ?? 0) + 1;
            continue;
        }
        if ($venda['cancelada']) {
            $totVendas['canceladas']++;
            continue;
        }
        $totVendas['ganhas']++;
        $totVendas['valor'] += $venda['valor_final'];
        $totVendas['pessoas'] += (int) $venda['pessoas'];
        $tipo = CRM_TIPOS_VENDA[$venda['tipo']] ?? 'Outra venda';
        $totVendas['por_tipo'][$tipo] ??= ['quantidade' => 0, 'valor' => 0.0];
        $totVendas['por_tipo'][$tipo]['quantidade']++;
        $totVendas['por_tipo'][$tipo]['valor'] += $venda['valor_final'];
        $casaVenda = (string) ($venda['churrascaria'] ?? '') !== '' ? (string) $venda['churrascaria'] : 'Sem casa informada';
        $totVendas['por_casa'][$casaVenda] ??= ['quantidade' => 0, 'valor' => 0.0];
        $totVendas['por_casa'][$casaVenda]['quantidade']++;
        $totVendas['por_casa'][$casaVenda]['valor'] += $venda['valor_final'];
        $diaVenda = substr($venda['criado_em'], 0, 10);
        if (isset($dias[$diaVenda])) {
            $dias[$diaVenda]['vendas']++;
            $dias[$diaVenda]['valor'] += $venda['valor_final'];
            $dias[$diaVenda]['pessoas'] += (int) $venda['pessoas'];
        }
        $canalVenda = (string) $venda['canal'];
        if (isset($canais[$canalVenda])) {
            $canais[$canalVenda]['vendas']++;
            $canais[$canalVenda]['valor'] += $venda['valor_final'];
        }
    }

    // Fecha as contas por pessoa.
    foreach ($pessoas as $chave => &$p) {
        $p['chave'] = (string) $chave;
        $p['conversas'] = count($p['conversas']);
        $p['tempo_ativo'] = crmRelTempoAtivo($p['momentos']);
        $p['media_real'] = crmRelMedia($p['espera_real']);
        $p['media_util'] = crmRelMedia($p['espera_util']);
        $p['mediana_util'] = crmRelMediana($p['espera_util']);
        $p['primeira_media'] = crmRelMedia($p['primeira_util']);
        $p['duracao_media'] = crmRelMedia($p['duracao']);
        $p['pct_meta'] = $p['respostas'] > 0 ? $p['na_meta'] / $p['respostas'] : null;
        $p['conversao'] = $p['conversas'] > 0 ? $p['vendas'] / $p['conversas'] : null;
        $p['ticket'] = $p['vendas'] > 0 ? $p['valor'] / $p['vendas'] : null;
        unset($p['momentos'], $p['espera_real'], $p['espera_util'], $p['primeira_util'], $p['duracao']);
    }
    unset($p);
    $pessoas = array_filter($pessoas, fn ($p) => $p['mensagens'] + $p['encerradas'] + $p['assumidas'] + $p['vendas'] + $p['perdidas'] > 0);
    uasort($pessoas, fn ($a, $b) => [$b['mensagens'], $b['vendas']] <=> [$a['mensagens'], $a['vendas']]);

    foreach ($dias as &$d) {
        $d['contatos'] = count($d['contatos']);
        $d['atendidos'] = count($d['atendidos']);
        $d['espera_media'] = crmRelMedia($d['espera_util']);
        unset($d['espera_util']);
    }
    unset($d);
    foreach ($canais as &$c) {
        $c['contatos'] = count($c['contatos']);
        $c['atendidos'] = count($c['atendidos']);
        $c['espera_media'] = crmRelMedia($c['espera_util']);
        unset($c['espera_util']);
    }
    unset($c);

    $atendidosTotal = count($atendidos);
    $totAtendimentos = count($listaAtendimentos);

    return [
        'periodo' => $periodo,
        'cartoes' => [
            'recebidas' => $tot['recebidas'],
            'respostas' => $tot['respostas'],
            'automaticas' => $tot['automaticas'],
            'lote' => $tot['lote'],
            'modelos' => $tot['modelos'],
            'midias_recebidas' => $tot['midias_recebidas'],
            'fora_horario' => $tot['fora_horario'],
            'contatos' => count($contatos),
            'novos' => $novos,
            'atendidos' => $atendidosTotal,
            'atendimentos' => $totAtendimentos,
            'sem_resposta' => $semResposta,
            'encerradas' => $encerradas,
            'primeira_media' => crmRelMedia($primeirasUtil),
            'primeira_mediana' => crmRelMediana($primeirasUtil),
            'primeira_real' => crmRelMedia($primeirasReal),
            'resposta_media' => crmRelMedia($esperasUtil),
            'resposta_mediana' => crmRelMediana($esperasUtil),
            'resposta_real' => crmRelMedia($esperasReal),
            'pct_meta' => $esperasUtil !== [] ? $tot['na_meta'] / count($esperasUtil) : null,
            'pct_rapidas' => $esperasUtil !== [] ? $tot['rapidas'] / count($esperasUtil) : null,
            'respostas_por_dia' => $tot['respostas'] / max(1, $periodo['dias']),
            'vendas' => $totVendas['ganhas'],
            'valor' => $totVendas['valor'],
            'pessoas_vendas' => $totVendas['pessoas'],
            'ticket' => $totVendas['ganhas'] > 0 ? $totVendas['valor'] / $totVendas['ganhas'] : null,
            'conversao' => $atendidosTotal > 0 ? $totVendas['ganhas'] / $atendidosTotal : null,
            'perdidas' => $totVendas['perdidas'],
            'canceladas' => $totVendas['canceladas'],
        ],
        'vendas_resumo' => $totVendas,
        'vendas' => $listaVendas,
        'pessoas' => $pessoas,
        'dias' => $dias,
        'canais' => $canais,
        'mapa_horas' => $mapaHoras,
        'espera_hora' => array_map('crmRelMedia', $esperaHora),
        'atendimentos' => $listaAtendimentos,
        'conversas' => $infoConversas,
    ];
}

/** Vendas e perdas registradas no período (com a reserva ligada e o canal da conversa). */
function crmRelVendas(PDO $pdo, array $periodo, string $canal = '', ?string $casa = null): array
{
    // Venda de um orçamento do funil pode não ter conversa: o nome vem do próprio orçamento.
    $sql = "SELECT v.*, r.status_reserva, r.valor AS reserva_valor, r.data_reserva, COALESCE(c.canal, '') AS canal,
                COALESCE(c.nome_contato, o.nome, '') AS nome_contato, c.usuario_social, COALESCE(c.contato_externo, '') AS contato_externo,
                o.id AS oportunidade_id
            FROM crm_vendas v LEFT JOIN crm_conversas c ON c.id = v.conversa_id LEFT JOIN reservas r ON r.id = v.reserva_id
                LEFT JOIN crm_oportunidades o ON o.venda_id = v.id
            WHERE v.criado_em >= ? AND v.criado_em < ?";
    $parametros = [$periodo['inicio'], $periodo['fim']];
    if ($canal !== '') {
        $sql .= ' AND c.canal = ?';
        $parametros[] = $canal;
    }
    if ($casa !== null) {
        $sql .= ' AND (v.churrascaria = ? OR v.churrascaria IS NULL)';
        $parametros[] = $casa;
    }
    $stmt = $pdo->prepare($sql . ' ORDER BY v.criado_em DESC, v.id DESC');
    $stmt->execute($parametros);

    return array_map('crmVendaCalculada', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Reservas criadas no período (em qualquer tela) por quem conversou com o CRM nos 7 dias antes da reserva.
 * Mostra o efeito do atendimento além das vendas registradas. Devolve ['total', 'pessoas', 'pelo_crm'].
 */
function crmRelReservasDeContatos(PDO $pdo, array $periodo, ?string $casa = null): array
{
    $sql = "SELECT id, telefone, pessoas, criado_em FROM reservas WHERE criado_em >= ? AND criado_em < ?";
    $parametros = [$periodo['inicio'], $periodo['fim']];
    if ($casa !== null) {
        $sql .= ' AND churrascaria = ?';
        $parametros[] = $casa;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($parametros);
    $reservas = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($reservas === []) {
        return ['total' => 0, 'pessoas' => 0, 'pelo_crm' => 0];
    }

    // Último contato do cliente por telefone (WhatsApp ou cliente ligado à conversa).
    $inicioBusca = (new DateTimeImmutable($periodo['inicio'], new DateTimeZone(CRM_FUSO)))->modify('-7 days')->format('Y-m-d H:i:s');
    $s = $pdo->prepare(
        "SELECT c.canal, c.contato_externo, cl.telefone AS telefone_cliente, m.criado_em
         FROM crm_mensagens m JOIN crm_conversas c ON c.id = m.conversa_id LEFT JOIN clientes cl ON cl.id = c.cliente_id
         WHERE m.direcao = 'entrada' AND m.criado_em >= ? AND m.criado_em < ?"
    );
    $s->execute([$inicioBusca, $periodo['fim']]);
    $contatosPorChave = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        foreach ([$linha['canal'] === 'whatsapp' ? $linha['contato_externo'] : null, $linha['telefone_cliente']] as $telefone) {
            $chave = $telefone !== null ? crmChaveTelefone((string) $telefone) : null;
            if ($chave !== null) {
                $contatosPorChave[$chave][] = strtotime($linha['criado_em']);
            }
        }
    }

    $pelo = $pdo->prepare('SELECT reserva_id FROM crm_vendas WHERE reserva_id IS NOT NULL AND criado_em >= ? AND criado_em < ?');
    $pelo->execute([$inicioBusca, $periodo['fim']]);
    $doCrm = array_flip(array_map('intval', $pelo->fetchAll(PDO::FETCH_COLUMN)));

    $total = $pessoas = $peloCrm = 0;
    foreach ($reservas as $reserva) {
        $chave = crmChaveTelefone((string) $reserva['telefone']);
        if ($chave === null || !isset($contatosPorChave[$chave])) {
            continue;
        }
        $criada = strtotime($reserva['criado_em']);
        foreach ($contatosPorChave[$chave] as $momento) {
            if ($momento <= $criada && $criada - $momento <= 7 * 86400) {
                $total++;
                $pessoas += (int) $reserva['pessoas'];
                $peloCrm += isset($doCrm[(int) $reserva['id']]) ? 1 : 0;
                break;
            }
        }
    }

    return ['total' => $total, 'pessoas' => $pessoas, 'pelo_crm' => $peloCrm];
}

/** Modelos cobrados no período, por categoria, com o custo estimado (mesma conta da tela de Configurações). */
function crmRelCusto(PDO $pdo, array $periodo): array
{
    $config = crmConfig();
    $stmt = $pdo->prepare(
        "SELECT template_categoria, SUM(cobravel = 1) FROM crm_mensagens
         WHERE tipo = 'template' AND status NOT IN ('falhou', 'simulada') AND criado_em >= ? AND criado_em < ?
         GROUP BY template_categoria"
    );
    $stmt->execute([$periodo['inicio'], $periodo['fim']]);
    $total = 0.0;
    $cobradas = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$categoria, $quantas]) {
        $cobradas += (int) $quantas;
        $total += (int) $quantas * ($config['preco_usd'][(string) $categoria] ?? 0) * $config['dolar'];
    }

    return ['cobradas' => $cobradas, 'total' => $total, 'com_iof' => $total * (1 + $config['iof'])];
}

/** Conversas esperando resposta agora (a mais antiga primeiro). */
function crmRelEsperandoAgora(PDO $pdo, int $limite = 8): array
{
    $stmt = $pdo->query(
        "SELECT c.id, c.canal, c.nome_contato, c.usuario_social, c.contato_externo, c.telefone, c.cliente_id, c.ultima_msg_cliente_em, c.responsavel_nome
         FROM crm_conversas c
         WHERE c.estado = 'aberta' AND c.descadastrado = 0 AND c.ultima_msg_cliente_em IS NOT NULL
           AND (c.ultima_msg_equipe_em IS NULL OR c.ultima_msg_equipe_em < c.ultima_msg_cliente_em)
         ORDER BY c.ultima_msg_cliente_em ASC LIMIT " . max(1, min(50, $limite))
    );

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ── Formatação ──────────────────────────────────────────────────────────────────

/** 75 → "1min 15s"; 4000 → "1h 07min"; null → "---". */
function crmRelDuracao(?float $segundos): string
{
    if ($segundos === null) {
        return '---';
    }
    $segundos = (int) round($segundos);
    if ($segundos < 60) {
        return $segundos . 's';
    }
    if ($segundos < 3600) {
        $min = intdiv($segundos, 60);
        $s = $segundos % 60;

        return $min . 'min' . ($s > 0 && $min < 10 ? ' ' . $s . 's' : '');
    }
    if ($segundos < 86400) {
        return intdiv($segundos, 3600) . 'h ' . sprintf('%02d', intdiv($segundos % 3600, 60)) . 'min';
    }

    return intdiv($segundos, 86400) . 'd ' . intdiv($segundos % 86400, 3600) . 'h';
}

function crmRelPorcento(?float $fracao): string
{
    return $fracao === null ? '---' : number_format($fracao * 100, $fracao < 0.1 && $fracao > 0 ? 1 : 0, ',', '.') . '%';
}

function crmRelNumero(float $numero, int $casas = 0): string
{
    return number_format($numero, $casas, ',', '.');
}

function crmRelDinheiro(float $valor): string
{
    return 'R$ ' . number_format($valor, 2, ',', '.');
}

/**
 * Variação em relação ao período anterior: ['texto' => '+12%', 'classe' => 'melhor'|'pior'|'igual'].
 * $menorMelhor: tempo de resposta (cair é bom).
 */
function crmRelVariacao(?float $atual, ?float $anterior, bool $menorMelhor = false): ?array
{
    if ($atual === null || $anterior === null) {
        return null;
    }
    if ($anterior == 0.0) {
        return $atual == 0.0 ? ['texto' => '=', 'classe' => 'igual'] : null;
    }
    $variacao = ($atual - $anterior) / abs($anterior);
    if (abs($variacao) < 0.005) {
        return ['texto' => '=', 'classe' => 'igual'];
    }
    $melhor = $menorMelhor ? $variacao < 0 : $variacao > 0;

    return [
        'texto' => ($variacao > 0 ? '+' : '−') . number_format(abs($variacao) * 100, 0, ',', '.') . '%',
        'classe' => $melhor ? 'melhor' : 'pior',
    ];
}

/** Nome de exibição de uma conversa do relatório. */
function crmRelNomeConversa(array $conversa): string
{
    $nome = trim((string) ($conversa['nome_contato'] ?? ''));
    if ($nome !== '') {
        return $nome;
    }
    if (!empty($conversa['usuario_social'])) {
        return '@' . $conversa['usuario_social'];
    }

    return ($conversa['canal'] ?? '') === 'whatsapp' ? crmTelefoneExibicao((string) $conversa['contato_externo']) : 'Contato sem nome';
}
