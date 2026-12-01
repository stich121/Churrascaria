<?php
// Envios em lote do CRM: lembrete de reserva, parabéns de aniversário e campanha.
// Sempre por modelo aprovado do WhatsApp (a única forma de a empresa puxar conversa pela API oficial).
// Como funciona:
// 1. crmDestinos*() montam a lista de quem pode receber, com o motivo de quem fica de fora
//    (sem telefone, descadastrado, já recebeu...). A tela mostra essa lista com caixas de seleção.
// 2. crmCriarLote() grava o lote e uma linha por destinatário em crm_envios, já com as variáveis do
//    modelo preenchidas. A coluna "chave" (única) impede mandar duas vezes o mesmo lembrete/parabéns.
// 3. crmProcessarEnvios() manda aos poucos: o navegador chama em sequência (barra de progresso) e o cron
//    também (crm-cron.php). Cada linha é "reservada" com UPDATE ... WHERE status = 'pendente' antes de
//    enviar, então duas abas ou o cron ao mesmo tempo nunca mandam a mesma mensagem duas vezes.
//    Se a Meta pedir para ir mais devagar, o lote para e continua na próxima rodada.

const CRM_TIPOS_ENVIO = [
    'lembrete' => 'Lembrete de reserva',
    'aniversario' => 'Parabéns de aniversário',
    'pesquisa' => 'Pesquisa de satisfação',
    'retorno' => 'Recuperar quem sumiu',
    'campanha' => 'Campanha',
];

const CRM_STATUS_ENVIO = [
    'pendente' => 'Na fila',
    'enviando' => 'Enviando',
    'enviado' => 'Enviado',
    'falhou' => 'Falhou',
    'ignorado' => 'Não enviado',
];

const CRM_LIMITE_LOTE = 1000;

// De onde sai cada variável do modelo ({{1}}, {{2}}...). As chaves são as de crmContexto().
const CRM_FONTES_VARIAVEL = [
    '' => 'Escolha...',
    'primeiro_nome' => 'Primeiro nome do cliente',
    'nome' => 'Nome completo do cliente',
    'saudacao' => 'Saudação (bom dia / boa tarde / boa noite)',
    'churrascaria' => 'Nome da churrascaria',
    'data_extenso' => 'Dia da reserva (sábado, 06/12)',
    'data' => 'Data da reserva (06/12)',
    'dia_semana' => 'Dia da semana da reserva',
    'hora' => 'Hora da reserva (20h)',
    'pessoas' => 'Nº de pessoas da reserva',
    'atendente' => 'Nome de quem envia',
    'fixo' => 'Texto fixo (escrito abaixo)',
];

// Modelos de exemplo (só no modo de teste) e texto sugerido para criar na Meta (README, seção CRM).
// Ao sincronizar com a Meta, os de exemplo somem; um modelo real com o mesmo nome herda o mapa de variáveis.
const CRM_MODELOS_EXEMPLO = [
    [
        'nome' => 'lembrete_reserva',
        'categoria' => 'UTILITY',
        'finalidade' => 'lembrete',
        'corpo' => "Olá, {{1}}! Passando para lembrar da sua reserva na {{2}}: {{3}}, às {{4}}, para {{5}} pessoa(s).\nPodemos confirmar?",
        'botoes' => [['tipo' => 'QUICK_REPLY', 'texto' => 'Confirmar presença'], ['tipo' => 'QUICK_REPLY', 'texto' => 'Preciso cancelar']],
        'mapa' => ['primeiro_nome', 'churrascaria', 'data_extenso', 'hora', 'pessoas'],
    ],
    [
        'nome' => 'confirmacao_reserva',
        'categoria' => 'UTILITY',
        'finalidade' => 'confirmacao',
        'corpo' => "Oi, {{1}}! Sua reserva na {{2}} está registrada: {{3}}, às {{4}}, para {{5}} pessoa(s).\nSe precisar mudar algo, é só responder esta mensagem.",
        'botoes' => [],
        'mapa' => ['primeiro_nome', 'churrascaria', 'data_extenso', 'hora', 'pessoas'],
    ],
    [
        'nome' => 'feliz_aniversario',
        'categoria' => 'MARKETING',
        'finalidade' => 'aniversario',
        'corpo' => "Feliz aniversário, {{1}}! 🎉 Toda a equipe da {{2}} deseja um dia muito especial. Venha comemorar com a gente!",
        'botoes' => [['tipo' => 'QUICK_REPLY', 'texto' => 'Quero reservar']],
        'mapa' => ['primeiro_nome', 'churrascaria'],
    ],
    [
        'nome' => 'retomar_atendimento',
        'categoria' => 'UTILITY',
        'finalidade' => 'retomar',
        'corpo' => 'Olá, {{1}}! Aqui é da {{2}}. Vimos sua mensagem e queremos continuar seu atendimento. Podemos ajudar?',
        'botoes' => [['tipo' => 'QUICK_REPLY', 'texto' => 'Sim, pode continuar']],
        'mapa' => ['primeiro_nome', 'churrascaria'],
    ],
    [
        'nome' => 'pesquisa_satisfacao',
        'categoria' => 'UTILITY',
        'finalidade' => 'pesquisa',
        'corpo' => "Olá, {{1}}! Obrigado pela visita à {{2}}. Como foi sua experiência com a gente?",
        'botoes' => [
            ['tipo' => 'QUICK_REPLY', 'texto' => 'Ótimo'],
            ['tipo' => 'QUICK_REPLY', 'texto' => 'Bom'],
            ['tipo' => 'QUICK_REPLY', 'texto' => 'Precisa melhorar'],
        ],
        'mapa' => ['primeiro_nome', 'churrascaria'],
    ],
    [
        'nome' => 'saudade_retorno',
        'categoria' => 'MARKETING',
        'finalidade' => 'retorno',
        'corpo' => "Olá, {{1}}! Faz tempo que não te vemos na {{2}} e estamos com saudade. Venha aproveitar nosso rodízio novamente!",
        'botoes' => [['tipo' => 'QUICK_REPLY', 'texto' => 'Quero reservar']],
        'mapa' => ['primeiro_nome', 'churrascaria'],
    ],
];

/**
 * Cria os modelos de exemplo (aprovados de mentira, só valem no modo de teste) e escolhe cada um para a
 * sua finalidade, se ainda não houver outro escolhido. Devolve quantos criou.
 */
function crmCriarModelosExemplo(PDO $pdo): int
{
    $agora = crmAgora();
    $inserir = $pdo->prepare(
        "INSERT IGNORE INTO crm_templates (nome, idioma, categoria, status, corpo, variaveis, botoes, mapa_variaveis, suportado, motivo, exemplo, sincronizado_em)
         VALUES (?, 'pt_BR', ?, 'APPROVED', ?, ?, ?, ?, 1, NULL, 1, ?)"
    );
    $buscar = $pdo->prepare("SELECT id FROM crm_templates WHERE nome = ? AND idioma = 'pt_BR'");
    $criados = 0;
    $finalidades = [];

    foreach (CRM_MODELOS_EXEMPLO as $modelo) {
        $inserir->execute([
            $modelo['nome'],
            $modelo['categoria'],
            $modelo['corpo'],
            count($modelo['mapa']),
            $modelo['botoes'] !== [] ? json_encode($modelo['botoes'], JSON_UNESCAPED_UNICODE) : null,
            json_encode(array_map(fn ($fonte) => ['fonte' => $fonte, 'texto' => ''], $modelo['mapa']), JSON_UNESCAPED_UNICODE),
            $agora,
        ]);
        $criados += $inserir->rowCount();
        $buscar->execute([$modelo['nome']]);
        $id = (int) $buscar->fetchColumn();
        if ($id > 0 && crmAjuste($pdo, 'modelo_' . $modelo['finalidade']) === '') {
            $finalidades['modelo_' . $modelo['finalidade']] = (string) $id;
        }
    }

    if ($finalidades !== []) {
        crmSalvarAjustes($pdo, $finalidades);
    }

    return $criados;
}

// ── Variáveis do modelo ─────────────────────────────────────────────────────────

/** Mapa padrão de um modelo novo: {{1}} = primeiro nome; o resto, a escolher. */
function crmMapaPadrao(int $quantidade): array
{
    $mapa = [];
    for ($i = 0; $i < $quantidade; $i++) {
        $mapa[] = ['fonte' => $i === 0 ? 'primeiro_nome' : '', 'texto' => ''];
    }

    return $mapa;
}

/** Mapa de variáveis do modelo, sempre com uma posição por variável. */
function crmMapaVariaveis(array $template): array
{
    $salvo = json_decode((string) ($template['mapa_variaveis'] ?? ''), true);
    $salvo = is_array($salvo) ? array_values($salvo) : [];
    $mapa = [];
    for ($i = 0; $i < (int) $template['variaveis']; $i++) {
        $item = is_array($salvo[$i] ?? null) ? $salvo[$i] : [];
        $fonte = (string) ($item['fonte'] ?? ($i === 0 ? 'primeiro_nome' : ''));
        $mapa[] = [
            'fonte' => array_key_exists($fonte, CRM_FONTES_VARIAVEL) ? $fonte : '',
            'texto' => crmVariavelTemplate((string) ($item['texto'] ?? '')),
        ];
    }

    return $mapa;
}

/** O mapa está completo (toda variável com fonte, e texto quando é fixo)? */
function crmMapaCompleto(array $mapa): bool
{
    foreach ($mapa as $item) {
        if ($item['fonte'] === '' || ($item['fonte'] === 'fixo' && $item['texto'] === '')) {
            return false;
        }
    }

    return true;
}

/** Valores das variáveis para um destinatário. $fixos (por posição) troca o texto fixo salvo no mapa. */
function crmVariaveisPara(array $mapa, array $contexto, array $fixos = []): array
{
    $valores = [];
    foreach ($mapa as $i => $item) {
        if ($item['fonte'] === 'fixo') {
            $valores[] = crmVariavelTemplate((string) ($fixos[$i] ?? $item['texto']));
        } else {
            $valores[] = crmVariavelTemplate((string) ($contexto[$item['fonte']] ?? ''));
        }
    }

    return $valores;
}

/** Preço em reais de uma mensagem do modelo (pela categoria, com o dólar do config.php). */
function crmPrecoTemplate(array $template): float
{
    $config = crmConfig();

    return ($config['preco_usd'][$template['categoria']] ?? 0) * $config['dolar'];
}

// ── Telefones ───────────────────────────────────────────────────────────────────

/**
 * Telefone do cadastro pronto para o WhatsApp: ['digitos' => '55...', 'bloqueio' => ?string, 'aviso' => ?string].
 * Bloqueio: não dá para mandar. Aviso: dá, mas provavelmente não chega (fica desmarcado).
 */
function crmTelefoneEnvio(string $telefone): array
{
    $digitos = ltrim(crmSoDigitos($telefone), '0');
    if ($digitos === '') {
        return ['digitos' => '', 'bloqueio' => 'Sem telefone', 'aviso' => null];
    }
    // Com "+" na frente, o número já vem com o código do país (ex.: +1 415...); sem ele, é do Brasil.
    if (!str_starts_with(ltrim($telefone), '+') && (strlen($digitos) === 10 || strlen($digitos) === 11)) {
        $digitos = '55' . $digitos;
    }
    if (!str_starts_with($digitos, '55')) {
        return preg_match('/^[1-9]\d{9,14}$/', $digitos)
            ? ['digitos' => $digitos, 'bloqueio' => null, 'aviso' => null] // número de outro país
            : ['digitos' => '', 'bloqueio' => 'Telefone incompleto', 'aviso' => null];
    }
    if (!preg_match('/^55\d{10,11}$/', $digitos)) {
        return ['digitos' => '', 'bloqueio' => 'Telefone incompleto', 'aviso' => null];
    }

    $local = substr($digitos, 4);
    if (strlen($local) === 8 && in_array($local[0], ['6', '7', '8', '9'], true)) {
        $digitos = substr($digitos, 0, 4) . '9' . $local; // celular cadastrado sem o nono dígito
    } elseif (strlen($local) === 8) {
        return ['digitos' => $digitos, 'bloqueio' => null, 'aviso' => 'Parece telefone fixo'];
    }

    return ['digitos' => $digitos, 'bloqueio' => null, 'aviso' => null];
}

/** Chaves (DDD + 8 dígitos) de quem pediu para não receber mensagens pelo WhatsApp. */
function crmChavesDescadastradas(PDO $pdo): array
{
    $chaves = [];
    foreach ($pdo->query("SELECT contato_externo FROM crm_conversas WHERE canal = 'whatsapp' AND descadastrado = 1")->fetchAll(PDO::FETCH_COLUMN) as $externo) {
        $chave = crmChaveTelefone((string) $externo);
        if ($chave !== null) {
            $chaves[$chave] = true;
        }
    }

    return $chaves;
}

/** Conversas do WhatsApp pela chave do telefone (para saber se a janela de 24 h está aberta). */
function crmConversasPorChave(PDO $pdo): array
{
    $mapa = [];
    foreach ($pdo->query("SELECT * FROM crm_conversas WHERE canal = 'whatsapp' ORDER BY ultima_msg_em")->fetchAll(PDO::FETCH_ASSOC) as $conversa) {
        $chave = crmChaveTelefone((string) $conversa['contato_externo']);
        if ($chave !== null) {
            $mapa[$chave] = $conversa; // a mais recente fica
        }
    }

    return $mapa;
}

/** Último envio de cada chave (lembrete:reserva:..., aniversario:...), com o status da mensagem no WhatsApp. */
function crmEnviosPorChave(PDO $pdo, array $chaves): array
{
    $chaves = array_values(array_unique(array_filter($chaves)));
    if ($chaves === []) {
        return [];
    }

    $marcadores = implode(',', array_fill(0, count($chaves), '?'));
    $stmt = $pdo->prepare(
        "SELECT e.*, m.status AS mensagem_status FROM crm_envios e LEFT JOIN crm_mensagens m ON m.id = e.mensagem_id
         WHERE e.chave IN ($marcadores)"
    );
    $stmt->execute($chaves);

    $mapa = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $envio) {
        $mapa[$envio['chave']] = $envio;
    }

    return $mapa;
}

/** Tira da fila os envios pendentes para um telefone (ex.: a pessoa pediu para sair). */
function crmCancelarEnviosDoTelefone(PDO $pdo, string $telefone, string $motivo): int
{
    $chave = crmChaveTelefone($telefone);
    if ($chave === null) {
        return 0;
    }

    $stmt = $pdo->prepare("SELECT id, telefone FROM crm_envios WHERE status = 'pendente' AND RIGHT(telefone, 8) = ?");
    $stmt->execute([substr($chave, -8)]);
    $cancelar = $pdo->prepare("UPDATE crm_envios SET status = 'ignorado', erro = ? WHERE id = ? AND status = 'pendente'");
    $total = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $envio) {
        if (crmChaveTelefone((string) $envio['telefone']) === $chave) {
            $cancelar->execute([mb_substr($motivo, 0, 255), $envio['id']]);
            $total += $cancelar->rowCount();
        }
    }

    return $total;
}

// ── Quem recebe ─────────────────────────────────────────────────────────────────

/**
 * Um destinatário: dados para a tela (nome, telefone, motivo) e para o envio (dígitos, chave, contexto).
 * 'bloqueio' = não pode receber (caixa desabilitada); 'aviso' = pode, mas começa desmarcado.
 */
function crmMontarDestino(array $base, string $telefone, array $descadastrados, array $conversas, array $envios): array
{
    $tel = crmTelefoneEnvio($telefone);
    $chaveTel = $tel['digitos'] !== '' ? crmChaveTelefone($tel['digitos']) : null;
    $conversa = $chaveTel !== null ? ($conversas[$chaveTel] ?? null) : null;
    $envio = $base['chave'] !== null ? ($envios[$base['chave']] ?? null) : null;

    $bloqueio = $tel['bloqueio'];
    if ($bloqueio === null && $chaveTel !== null && isset($descadastrados[$chaveTel])) {
        $bloqueio = 'Pediu para não receber mensagens';
    }
    if ($bloqueio === null && $envio !== null && in_array($envio['status'], ['pendente', 'enviando', 'enviado'], true)) {
        $bloqueio = $envio['status'] === 'enviado'
            ? 'Já enviado em ' . crmFormatarDataHora($envio['enviado_em'] ?? $envio['criado_em'])
            : 'Já está na fila de envio';
    }

    return array_merge($base, [
        'telefone' => $telefone,
        'digitos' => $tel['digitos'],
        'chave_telefone' => $chaveTel,
        'bloqueio' => $bloqueio,
        'aviso' => $base['aviso'] ?? $tel['aviso'],
        'conversa' => $conversa,
        'janela_aberta' => $conversa !== null && crmJanela($conversa)['estado'] === 'aberta',
        'envio' => $envio,
    ]);
}

function crmChaveLembrete(array $reserva): string
{
    return 'lembrete:reserva:' . (int) $reserva['id'] . ':' . substr((string) $reserva['data_reserva'], 0, 10);
}

/**
 * Chave do parabéns de um cliente pela ficha da conversa: o ano do aniversário mais próximo (até 7 dias à
 * frente, que no fim de dezembro pode ser o ano que vem) ou, fora disso, o deste ano.
 */
function crmChaveParabens(array $cliente): string
{
    $aniversario = crmAniversario($cliente['data_nascimento'] ?? null);
    $ano = $aniversario !== null && $aniversario['dias'] <= 7 ? (int) substr($aniversario['proximo'], 0, 4) : (int) crmAgoraDt()->format('Y');

    return 'aniversario:' . $ano . ':cliente:' . (int) $cliente['id'];
}

/**
 * Reservas (status Reservado) de um dia, para o lembrete. Com $apenasPendentes, as já confirmadas
 * aparecem desmarcadas ("Já confirmada"). $casa: nome da churrascaria ou null para as duas.
 */
function crmDestinosLembrete(PDO $pdo, string $data, ?string $casa, bool $apenasPendentes): array
{
    $sql = "SELECT * FROM reservas WHERE data_reserva = ? AND status_reserva = 'Reservado'";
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
    $envios = crmEnviosPorChave($pdo, array_map('crmChaveLembrete', $reservas));

    $destinos = [];
    foreach ($reservas as $reserva) {
        $cliente = $clientes[crmChaveTelefone((string) $reserva['telefone'])] ?? null;
        $destinos[] = crmMontarDestino([
            'id' => (int) $reserva['id'],
            'chave' => crmChaveLembrete($reserva),
            'cliente_id' => $cliente !== null ? (int) $cliente['id'] : null,
            'reserva_id' => (int) $reserva['id'],
            'nome' => (string) $reserva['nome_cliente'],
            'reserva' => $reserva,
            'cliente' => $cliente,
            'aviso' => $apenasPendentes && $reserva['confirmacao'] === 'Confirmado' ? 'Já confirmada' : null,
            'contexto' => crmContexto(null, $cliente, $reserva),
        ], (string) $reserva['telefone'], $descadastrados, $conversas, $envios);
    }

    return $destinos;
}

/**
 * Aniversariantes: 'hoje', 'semana' (hoje e os 6 dias seguintes) ou 'mes' ($mes = 1..12).
 * A chave do parabéns leva o ano do aniversário: no ano seguinte pode mandar de novo.
 */
function crmDestinosAniversario(PDO $pdo, string $periodo, ?int $mes, ?string $casa): array
{
    $hoje = crmAgoraDt()->setTime(0, 0);
    $condicao = '';
    $parametros = [];

    if ($periodo === 'mes') {
        $mes = $mes !== null && $mes >= 1 && $mes <= 12 ? $mes : (int) $hoje->format('n');
        $condicao = 'MONTH(data_nascimento) = ?';
        $parametros[] = $mes;
    } else {
        $dias = [];
        for ($i = 0; $i < ($periodo === 'semana' ? 7 : 1); $i++) {
            $dia = (clone $hoje)->modify('+' . $i . ' days');
            $dias[] = (int) $dia->format('nd'); // mês*100+dia (ex.: 1201): compara número, não texto
            if ($dia->format('m-d') === '02-28' && !checkdate(2, 29, (int) $dia->format('Y'))) {
                $dias[] = 229; // nascido em 29/02 comemora em 28/02 nos anos comuns
            }
        }
        // Número em vez de DATE_FORMAT(...) = '12-01': no MySQL da Hostinger a comparação de texto
        // gerado com o parâmetro dava "Illegal mix of collations" (erro 1267).
        $condicao = "MONTH(data_nascimento) * 100 + DAY(data_nascimento) IN (" . implode(',', array_fill(0, count($dias), '?')) . ')';
        $parametros = $dias;
    }

    $sql = 'SELECT * FROM clientes WHERE data_nascimento IS NOT NULL AND ' . $condicao;
    if ($casa !== null) {
        $sql .= ' AND churrascaria = ?';
        $parametros[] = $casa;
    }
    $stmt = $pdo->prepare($sql . ' ORDER BY MONTH(data_nascimento), DAY(data_nascimento), nome');
    $stmt->execute($parametros);
    $clientes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // A chave leva o ano do aniversário a que o parabéns se refere: no mês escolhido, o deste ano;
    // em "hoje"/"semana", o do próximo aniversário (no fim de dezembro, pode ser o ano que vem).
    $ano = (int) $hoje->format('Y');
    $chaveDe = function (array $cliente) use ($periodo, $ano): string {
        $anoAniversario = $ano;
        if ($periodo !== 'mes') {
            $aniversario = crmAniversario((string) $cliente['data_nascimento']);
            $anoAniversario = $aniversario !== null ? (int) substr($aniversario['proximo'], 0, 4) : $ano;
        }

        return 'aniversario:' . $anoAniversario . ':cliente:' . (int) $cliente['id'];
    };

    $descadastrados = crmChavesDescadastradas($pdo);
    $conversas = crmConversasPorChave($pdo);
    $envios = crmEnviosPorChave($pdo, array_map($chaveDe, $clientes));
    $proximas = crmMapaReservasProximas($pdo, 60);
    $ultimas = crmUltimaReservaPorChave($pdo);

    $destinos = [];
    foreach ($clientes as $cliente) {
        $aniversario = crmAniversario((string) $cliente['data_nascimento']);
        $chaveTel = crmChaveTelefone((string) $cliente['telefone']);
        // Só quem faz aniversário hoje começa marcado: "Feliz aniversário" adiantado ou atrasado fica a critério
        // de quem envia (aparece desmarcado, com o motivo).
        $aviso = null;
        if ($aniversario !== null && $aniversario['dias'] > 0) {
            if ($periodo === 'mes' && (int) substr($aniversario['proximo'], 0, 4) > $ano) {
                $aviso = 'O aniversário deste ano já passou';
            } else {
                $aviso = 'Faltam ' . $aniversario['dias'] . ($aniversario['dias'] === 1 ? ' dia' : ' dias');
            }
        }
        $destinos[] = crmMontarDestino([
            'id' => (int) $cliente['id'],
            'chave' => $chaveDe($cliente),
            'cliente_id' => (int) $cliente['id'],
            'reserva_id' => null,
            'nome' => (string) $cliente['nome'],
            'cliente' => $cliente,
            'aniversario' => $aniversario,
            'ultima_reserva' => $chaveTel !== null ? ($ultimas[$chaveTel] ?? null) : null,
            'aviso' => $aviso,
            'contexto' => crmContexto(null, $cliente, $chaveTel !== null ? ($proximas[$chaveTel] ?? null) : null),
        ], (string) $cliente['telefone'], $descadastrados, $conversas, $envios);
    }

    return $destinos;
}

/** Data da última reserva (que não foi cancelada) de cada telefone. */
function crmUltimaReservaPorChave(PDO $pdo): array
{
    $mapa = [];
    try {
        $linhas = $pdo->query("SELECT telefone, MAX(data_reserva) AS ultima FROM reservas WHERE status_reserva = 'Reservado' GROUP BY telefone")
            ->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return $mapa;
    }

    foreach ($linhas as $linha) {
        $chave = crmChaveTelefone((string) $linha['telefone']);
        if ($chave !== null && (!isset($mapa[$chave]) || $linha['ultima'] > $mapa[$chave])) {
            $mapa[$chave] = (string) $linha['ultima'];
        }
    }

    return $mapa;
}

const CRM_PUBLICOS_CAMPANHA = [
    'todos' => 'Todos os clientes com telefone',
    'aniversariantes_mes' => 'Aniversariantes de um mês',
    'inativos' => 'Clientes sem reserva há mais de N dias',
    'vieram' => 'Clientes com reserva entre duas datas',
    'reserva_dia' => 'Clientes com reserva em um dia',
];

/**
 * Público de uma campanha. $filtro: publico, casa (nome ou null), mes, dias, de, ate, data, nunca (inclui quem
 * nunca reservou, no público "inativos"). Sem chave: a mesma campanha pode ser repetida em outro dia.
 */
function crmDestinosCampanha(PDO $pdo, array $filtro): array
{
    $publico = array_key_exists($filtro['publico'] ?? '', CRM_PUBLICOS_CAMPANHA) ? $filtro['publico'] : 'todos';
    $casa = $filtro['casa'] ?? null;
    $hoje = crmHojeYmd();
    $clientes = array_values(crmMapaClientesPorChave($pdo));
    $selecionados = [];
    $reservaDoDestino = [];

    if (in_array($publico, ['vieram', 'reserva_dia'], true)) {
        $de = $publico === 'reserva_dia' ? (string) ($filtro['data'] ?? $hoje) : (string) ($filtro['de'] ?? $hoje);
        $ate = $publico === 'reserva_dia' ? $de : (string) ($filtro['ate'] ?? $hoje);
        $sql = "SELECT * FROM reservas WHERE status_reserva = 'Reservado' AND data_reserva BETWEEN ? AND ?";
        $parametros = [$de, $ate];
        if ($publico === 'vieram') {
            $sql .= ' AND (pessoas_compareceram IS NULL OR pessoas_compareceram > 0)';
        }
        if ($casa !== null) {
            $sql .= ' AND churrascaria = ?';
            $parametros[] = $casa;
        }
        $stmt = $pdo->prepare($sql . ' ORDER BY data_reserva DESC, hora_reserva');
        $stmt->execute($parametros);
        $porChave = crmMapaClientesPorChave($pdo);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $reserva) {
            $chave = crmChaveTelefone((string) $reserva['telefone']);
            if ($chave === null || isset($selecionados[$chave])) {
                continue;
            }
            // Reserva sem cliente cadastrado também entra (com o nome e o telefone da reserva).
            $selecionados[$chave] = $porChave[$chave] ?? ['id' => null, 'nome' => $reserva['nome_cliente'], 'telefone' => $reserva['telefone'], 'churrascaria' => $reserva['churrascaria'], 'data_nascimento' => null];
            $reservaDoDestino[$chave] = $reserva;
        }
    } else {
        $ultimas = $publico === 'inativos' ? crmUltimaReservaPorChave($pdo) : [];
        $limiteInativo = (new DateTime($hoje))->modify('-' . max(1, (int) ($filtro['dias'] ?? 90)) . ' days')->format('Y-m-d');
        $mes = (int) ($filtro['mes'] ?? 0);
        foreach ($clientes as $cliente) {
            if ($casa !== null && $cliente['churrascaria'] !== $casa) {
                continue;
            }
            $chave = crmChaveTelefone((string) $cliente['telefone']);
            if ($chave === null) {
                continue;
            }
            if ($publico === 'aniversariantes_mes' && (empty($cliente['data_nascimento']) || (int) substr((string) $cliente['data_nascimento'], 5, 2) !== $mes)) {
                continue;
            }
            if ($publico === 'inativos') {
                $ultima = $ultimas[$chave] ?? null;
                if ($ultima === null ? empty($filtro['nunca']) : $ultima >= $limiteInativo) {
                    continue;
                }
            }
            $selecionados[$chave] = $cliente;
        }
    }

    $descadastrados = crmChavesDescadastradas($pdo);
    $conversas = crmConversasPorChave($pdo);
    $proximas = crmMapaReservasProximas($pdo, 60);

    $destinos = [];
    foreach ($selecionados as $chave => $cliente) {
        $reserva = $reservaDoDestino[$chave] ?? ($proximas[$chave] ?? null);
        $destinos[] = crmMontarDestino([
            'id' => $cliente['id'] !== null ? (int) $cliente['id'] : null,
            'chave' => null,
            'cliente_id' => $cliente['id'] !== null ? (int) $cliente['id'] : null,
            'reserva_id' => isset($reservaDoDestino[$chave]) ? (int) $reserva['id'] : null,
            'nome' => (string) $cliente['nome'],
            'cliente' => $cliente,
            'reserva' => $reserva,
            'contexto' => crmContexto(null, $cliente['id'] !== null ? $cliente : null, $reserva),
        ], (string) $cliente['telefone'], $descadastrados, $conversas, []);
    }

    usort($destinos, fn ($a, $b) => strcasecmp($a['nome'], $b['nome']));

    return $destinos;
}

/**
 * Público pronto "Recuperar quem sumiu": clientes com reserva anterior que não reservam há mais de $dias dias
 * (ou quem nunca reservou, quando $incluirNunca = true). Mostra a data da última reserva, há quantos dias
 * sumiu e quantas vezes já veio, ordenado por quem veio mais vezes / está sumido há mais tempo.
 */
function crmDestinosRetorno(PDO $pdo, int $dias, ?string $casa, bool $incluirNunca = false): array
{
    $dias = max(7, min(3650, $dias));
    $hojeDt = crmAgoraDt()->setTime(0, 0);
    $limite = (clone $hojeDt)->modify('-' . $dias . ' days')->format('Y-m-d');

    $statsPorChave = [];
    try {
        $sqlRes = "SELECT telefone, MAX(data_reserva) AS ultima, COUNT(*) AS total
                   FROM reservas WHERE status_reserva = 'Reservado'
                   GROUP BY telefone";
        foreach ($pdo->query($sqlRes)->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            $chave = crmChaveTelefone((string) $linha['telefone']);
            if ($chave === null) {
                continue;
            }
            if (!isset($statsPorChave[$chave])) {
                $statsPorChave[$chave] = ['ultima' => (string) $linha['ultima'], 'total' => (int) $linha['total']];
            } else {
                $statsPorChave[$chave]['total'] += (int) $linha['total'];
                if ($linha['ultima'] > $statsPorChave[$chave]['ultima']) {
                    $statsPorChave[$chave]['ultima'] = (string) $linha['ultima'];
                }
            }
        }
    } catch (PDOException $e) {
    }

    // Último envio de retorno por telefone (só para avisar se já recebeu nos últimos 60 dias).
    $retornoRecente = [];
    try {
        $limiteRecente = (clone $hojeDt)->modify('-60 days')->format('Y-m-d 00:00:00');
        $stmtRec = $pdo->prepare("SELECT telefone, MAX(enviado_em) AS em FROM crm_envios WHERE tipo = 'retorno' AND status = 'enviado' AND enviado_em >= ? GROUP BY telefone");
        $stmtRec->execute([$limiteRecente]);
        foreach ($stmtRec->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            $chave = crmChaveTelefone((string) $linha['telefone']);
            if ($chave !== null) {
                $retornoRecente[$chave] = (string) $linha['em'];
            }
        }
    } catch (PDOException $e) {
    }

    $descadastrados = crmChavesDescadastradas($pdo);
    $conversas = crmConversasPorChave($pdo);
    $clientes = array_values(crmMapaClientesPorChave($pdo));

    $destinos = [];
    foreach ($clientes as $cliente) {
        if ($casa !== null && $cliente['churrascaria'] !== $casa) {
            continue;
        }
        $chave = crmChaveTelefone((string) $cliente['telefone']);
        if ($chave === null) {
            continue;
        }
        $stats = $statsPorChave[$chave] ?? null;
        $ultima = $stats['ultima'] ?? null;
        if ($ultima === null ? !$incluirNunca : $ultima >= $limite) {
            continue;
        }

        $diasSumido = null;
        if ($ultima !== null) {
            $dtUlt = DateTime::createFromFormat('!Y-m-d', substr($ultima, 0, 10), new DateTimeZone(CRM_FUSO));
            if ($dtUlt) {
                $diasSumido = (int) $dtUlt->diff($hojeDt)->days;
            }
        }

        $aviso = isset($retornoRecente[$chave])
            ? 'Já recebeu campanha de retorno em ' . crmFormatarDataHora($retornoRecente[$chave])
            : null;

        $destinos[] = crmMontarDestino([
            'id' => (int) $cliente['id'],
            'chave' => null,
            'cliente_id' => (int) $cliente['id'],
            'reserva_id' => null,
            'nome' => (string) $cliente['nome'],
            'cliente' => $cliente,
            'ultima_reserva' => $ultima,
            'dias_sumido' => $diasSumido,
            'total_reservas' => (int) ($stats['total'] ?? 0),
            'aviso' => $aviso,
            'contexto' => crmContexto(null, $cliente, null),
        ], (string) $cliente['telefone'], $descadastrados, $conversas, []);
    }

    usort($destinos, fn ($a, $b) => ($b['total_reservas'] <=> $a['total_reservas']) ?: (($b['dias_sumido'] ?? 0) <=> ($a['dias_sumido'] ?? 0)) ?: strcasecmp($a['nome'], $b['nome']));

    return $destinos;
}

/**
 * Sem escolha linha a linha (automações e campanha), quem tem aviso fica de fora: reserva já confirmada,
 * telefone que parece fixo, aniversário que não é hoje...
 */
function crmSomenteSemAviso(array $destinos): array
{
    foreach ($destinos as &$destino) {
        if ($destino['bloqueio'] === null && ($destino['aviso'] ?? null) !== null) {
            $destino['bloqueio'] = $destino['aviso'];
        }
    }
    unset($destino);

    return $destinos;
}

// ── Lote e fila ─────────────────────────────────────────────────────────────────

/**
 * Grava o lote com os destinatários sem bloqueio (um por telefone). $fixos: textos fixos desta vez,
 * por posição da variável. Devolve ['ok' => bool, 'erro' => ?string, 'lote_id' => ?int, 'total' => int,
 * 'pulados' => [motivo => quantidade]].
 */
function crmCriarLote(PDO $pdo, string $tipo, string $descricao, array $template, array $destinos, array $autor, bool $automatico = false, array $fixos = []): array
{
    $resposta = ['ok' => false, 'erro' => null, 'lote_id' => null, 'total' => 0, 'pulados' => []];
    if (!array_key_exists($tipo, CRM_TIPOS_ENVIO)) {
        $resposta['erro'] = 'Tipo de envio inválido.';

        return $resposta;
    }
    if ($template['status'] !== 'APPROVED' || empty($template['suportado'])) {
        $resposta['erro'] = 'O modelo escolhido não está aprovado ou não é suportado.';

        return $resposta;
    }
    if (!empty($template['exemplo']) && crmWhatsappConfigurado()) {
        $resposta['erro'] = 'Modelo de exemplo: crie o modelo na Meta e sincronize antes de enviar.';

        return $resposta;
    }

    $mapa = crmMapaVariaveis($template);
    $validos = [];
    $vistos = [];
    foreach ($destinos as $destino) {
        $motivo = $destino['bloqueio'] ?? null;
        if ($motivo === null && $destino['digitos'] === '') {
            $motivo = 'Sem telefone';
        }
        if ($motivo === null && isset($vistos[$destino['chave_telefone']])) {
            $motivo = 'Telefone repetido';
        }
        $variaveis = $motivo === null ? crmVariaveisPara($mapa, $destino['contexto'], $fixos) : [];
        if ($motivo === null && in_array('', $variaveis, true)) {
            $motivo = 'Variável do modelo sem valor';
        }
        if ($motivo !== null) {
            $grupo = preg_replace('/ em \d{2}\/\d{2}\/\d{4} \d{2}:\d{2}$/', '', $motivo) ?? $motivo; // "Já enviado em 01/12 10:02" conta junto
            $resposta['pulados'][$grupo] = ($resposta['pulados'][$grupo] ?? 0) + 1;
            continue;
        }
        $vistos[$destino['chave_telefone']] = true;
        $validos[] = $destino + ['variaveis' => $variaveis];
    }

    if ($validos === []) {
        $resposta['erro'] = 'Ninguém para receber' . crmTextoPulados($resposta['pulados']) . '.';

        return $resposta;
    }
    if (count($validos) > CRM_LIMITE_LOTE) {
        $resposta['erro'] = 'São ' . count($validos) . ' destinatários: o limite por envio é ' . CRM_LIMITE_LOTE . '. Divida por casa ou por período.';

        return $resposta;
    }

    $agora = crmAgora();
    $pdo->prepare(
        'INSERT INTO crm_lotes (tipo, descricao, template_id, template_nome, template_categoria, total, automatico, criado_por_id, criado_por_nome, criado_em)
         VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, ?)'
    )->execute([
        $tipo, mb_substr($descricao, 0, 200), (int) $template['id'], $template['nome'], $template['categoria'],
        $automatico ? 1 : 0, $autor['id'] ?? null, mb_substr((string) ($autor['nome'] ?? ''), 0, 100), $agora,
    ]);
    $loteId = (int) $pdo->lastInsertId();

    $inserir = $pdo->prepare(
        'INSERT INTO crm_envios (lote_id, tipo, chave, cliente_id, reserva_id, nome, telefone, variaveis, status, criado_em)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $existente = $pdo->prepare('SELECT id, status FROM crm_envios WHERE chave = ?');
    $refazer = $pdo->prepare(
        "UPDATE crm_envios SET lote_id = ?, variaveis = ?, status = 'pendente', erro = NULL, conversa_id = NULL, mensagem_id = NULL,
            tentado_em = NULL, enviado_em = NULL, criado_em = ? WHERE id = ? AND status IN ('falhou', 'ignorado')"
    );

    $total = 0;
    foreach ($validos as $destino) {
        $variaveisJson = json_encode($destino['variaveis'], JSON_UNESCAPED_UNICODE);
        try {
            $inserir->execute([
                $loteId, $tipo, $destino['chave'], $destino['cliente_id'], $destino['reserva_id'],
                mb_substr($destino['nome'], 0, 100), $destino['digitos'], $variaveisJson, 'pendente', $agora,
            ]);
            $total++;
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062 || $destino['chave'] === null) {
                throw $e;
            }
            // A mesma chave já existe: se falhou antes, entra de novo neste lote; se foi enviada, fica de fora.
            $existente->execute([$destino['chave']]);
            $linha = $existente->fetch(PDO::FETCH_ASSOC);
            $refazer->execute([$loteId, $variaveisJson, $agora, $linha['id'] ?? 0]);
            if ($refazer->rowCount() > 0) {
                $total++;
            } else {
                $resposta['pulados']['Já enviado'] = ($resposta['pulados']['Já enviado'] ?? 0) + 1;
            }
        }
    }

    if ($total === 0) {
        $pdo->prepare('DELETE FROM crm_lotes WHERE id = ?')->execute([$loteId]);
        $resposta['erro'] = 'Ninguém para receber' . crmTextoPulados($resposta['pulados']) . '.';

        return $resposta;
    }

    $pdo->prepare('UPDATE crm_lotes SET total = ? WHERE id = ?')->execute([$total, $loteId]);
    Logger::audit('crm_lote_criado', [
        'lote_id' => $loteId,
        'tipo' => $tipo,
        'template' => $template['nome'],
        'total' => $total,
        'automatico' => $automatico,
    ]);

    return ['ok' => true, 'erro' => null, 'lote_id' => $loteId, 'total' => $total, 'pulados' => $resposta['pulados']];
}

/** Marca como falha o que ficou "enviando" por mais de 10 minutos (o PHP caiu no meio). */
function crmLiberarTravados(PDO $pdo): int
{
    $limite = crmAgoraDt()->modify('-10 minutes')->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare(
        "UPDATE crm_envios SET status = 'falhou', erro = 'Envio interrompido no meio: confira a conversa antes de reenviar.'
         WHERE status = 'enviando' AND tentado_em < ?"
    );
    $stmt->execute([$limite]);

    return $stmt->rowCount();
}

/**
 * Manda os envios pendentes (de um lote ou de todos), até $limite ou $tempoMaximo segundos.
 * Devolve ['processados', 'enviados', 'falhas', 'ignorados', 'pendentes', 'parado' => ?string].
 */
function crmProcessarEnvios(PDO $pdo, ?int $loteId, int $limite, float $tempoMaximo): array
{
    $inicio = microtime(true);
    $resultado = ['processados' => 0, 'enviados' => 0, 'falhas' => 0, 'ignorados' => 0, 'pendentes' => 0, 'parado' => null];
    $filtroLote = $loteId !== null ? ' AND lote_id = ' . (int) $loteId : '';
    $reservar = $pdo->prepare("UPDATE crm_envios SET status = 'enviando', tentado_em = ? WHERE id = ? AND status = 'pendente'");
    $finalizar = $pdo->prepare('UPDATE crm_envios SET status = ?, erro = ?, conversa_id = ?, mensagem_id = ?, enviado_em = ? WHERE id = ?');
    $templates = [];

    while ($resultado['processados'] < $limite && microtime(true) - $inicio < $tempoMaximo) {
        $proximo = $pdo->query("SELECT id FROM crm_envios WHERE status = 'pendente'" . $filtroLote . ' ORDER BY id LIMIT 1')->fetchColumn();
        if ($proximo === false) {
            break;
        }
        $reservar->execute([crmAgora(), (int) $proximo]);
        if ($reservar->rowCount() === 0) {
            continue; // outra aba ou o cron pegou esta linha
        }

        $stmt = $pdo->prepare(
            'SELECT e.*, l.template_id, l.automatico, l.criado_por_id, l.criado_por_nome FROM crm_envios e
             JOIN crm_lotes l ON l.id = e.lote_id WHERE e.id = ?'
        );
        $stmt->execute([(int) $proximo]);
        $envio = $stmt->fetch(PDO::FETCH_ASSOC);
        $resultado['processados']++;

        $templateId = (int) $envio['template_id'];
        $templates[$templateId] = $templates[$templateId] ?? crmBuscarTemplate($pdo, $templateId);
        $template = $templates[$templateId];
        if ($template === null) {
            $finalizar->execute(['falhou', 'O modelo foi apagado ou não existe mais na Meta.', null, null, null, $envio['id']]);
            $resultado['falhas']++;
            continue;
        }

        $conversaExistia = crmConversaPorTelefone($pdo, (string) $envio['telefone']);
        if ($conversaExistia !== null && !empty($conversaExistia['descadastrado'])) {
            $finalizar->execute(['ignorado', 'O contato pediu para não receber mensagens.', (int) $conversaExistia['id'], null, null, $envio['id']]);
            $resultado['ignorados']++;
            continue;
        }
        $conversa = $conversaExistia ?? crmObterConversa($pdo, 'whatsapp', (string) $envio['telefone'], $envio['nome'] !== '' ? $envio['nome'] : null);

        $autor = !empty($envio['automatico'])
            ? ['id' => null, 'nome' => CRM_AUTOR_AUTOMATICO]
            : ['id' => $envio['criado_por_id'] !== null ? (int) $envio['criado_por_id'] : null, 'nome' => (string) $envio['criado_por_nome']];
        $variaveis = json_decode((string) $envio['variaveis'], true);
        $envioResultado = crmEnviarTemplate($pdo, $conversa, $template, is_array($variaveis) ? $variaveis : [], $autor, [
            'reserva_id' => $envio['reserva_id'] !== null ? (int) $envio['reserva_id'] : null,
            'payload_tipo' => $envio['tipo'] === 'pesquisa' ? 'pesquisa' : 'reserva',
            'automatica' => !empty($envio['automatico']),
        ]);

        if ($envioResultado['limite']) {
            // A Meta pediu para ir devagar: esta volta para a fila e o lote para por aqui (sem deixar balão de erro).
            if ($conversaExistia === null) {
                $pdo->prepare('DELETE FROM crm_conversas WHERE id = ?')->execute([(int) $conversa['id']]);
            } elseif ($envioResultado['mensagem_id'] !== null) {
                $pdo->prepare('DELETE FROM crm_mensagens WHERE id = ?')->execute([$envioResultado['mensagem_id']]);
            }
            $pdo->prepare("UPDATE crm_envios SET status = 'pendente', tentado_em = NULL WHERE id = ?")->execute([$envio['id']]);
            $resultado['processados']--;
            $resultado['parado'] = 'a Meta pediu para esperar; o resto sai na próxima rodada';
            break;
        }

        $conversaId = (int) $conversa['id'];
        $mensagemId = $envioResultado['mensagem_id'];
        if (!$envioResultado['ok'] && $conversaExistia === null) {
            // Igual à "Nova conversa": se a Meta recusou o primeiro contato, a conversa nova não fica.
            $pdo->prepare('DELETE FROM crm_conversas WHERE id = ?')->execute([$conversaId]);
            $conversaId = null;
            $mensagemId = null;
        }

        $finalizar->execute([
            $envioResultado['ok'] ? 'enviado' : 'falhou',
            $envioResultado['ok'] ? null : mb_substr((string) $envioResultado['erro'], 0, 255),
            $conversaId,
            $mensagemId,
            $envioResultado['ok'] ? crmAgora() : null,
            $envio['id'],
        ]);
        if ($envioResultado['ok'] && $envio['tipo'] === 'pesquisa') {
            crmRegistrarPesquisaEnviada($pdo, $envio, $conversa);
        }
        $resultado[$envioResultado['ok'] ? 'enviados' : 'falhas']++;
    }

    $resultado['pendentes'] = (int) $pdo->query("SELECT COUNT(*) FROM crm_envios WHERE status = 'pendente'" . $filtroLote)->fetchColumn();

    return $resultado;
}

/** Contagem por status de um lote. */
function crmResumoLote(PDO $pdo, int $loteId): array
{
    $resumo = array_fill_keys(array_keys(CRM_STATUS_ENVIO), 0);
    $stmt = $pdo->prepare('SELECT status, COUNT(*) AS total FROM crm_envios WHERE lote_id = ? GROUP BY status');
    $stmt->execute([$loteId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $resumo[$linha['status']] = (int) $linha['total'];
    }
    $resumo['total'] = array_sum($resumo);

    return $resumo;
}
