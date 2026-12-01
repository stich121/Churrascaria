<?php
// Ponte do CRM com as reservas e os clientes do sistema. A ligação é sempre o telefone
// (DDD + 8 últimos dígitos, crmChaveTelefone), porque a reserva guarda o telefone digitado,
// sem o id do cliente, e a Meta às vezes manda o número sem o nono dígito.
// Usado pela ficha do contato (crm.php), pelos envios (crm-envios.php) e pelo webhook
// (botões "Confirmar"/"Cancelar" do lembrete). Não depende de sessão nem do auth.php.

const CRM_DIAS_SEMANA = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];
const CRM_MESES = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
// Igual ao CHURRASCARIA_PADRAO do auth.php (o webhook e o cron não carregam o auth.php).
const CRM_CHURRASCARIA_PADRAO = 'Churrascaria Pampulha';
// Igual ao CHURRASCARIAS_RESERVA do auth.php, para o que roda sem login (webhook e cron).
const CRM_CASAS = [CRM_CHURRASCARIA_PADRAO, 'Casarão Itau'];
const CRM_AUTOR_CLIENTE_WHATSAPP = 'Cliente pelo WhatsApp (CRM)';

function crmAgoraDt(): DateTime
{
    return new DateTime('now', new DateTimeZone(CRM_FUSO));
}

function crmHojeYmd(): string
{
    return crmAgoraDt()->format('Y-m-d');
}

/** "06/12 (sáb)". */
function crmDataCurta(string $data): string
{
    $dt = DateTime::createFromFormat('!Y-m-d', substr($data, 0, 10), new DateTimeZone(CRM_FUSO));
    if (!$dt) {
        return $data;
    }

    return $dt->format('d/m') . ' (' . mb_substr(CRM_DIAS_SEMANA[(int) $dt->format('w')], 0, 3) . ')';
}

/** "sábado, 06/12" (com "hoje"/"amanhã" quando $relativo). */
function crmDataExtenso(string $data, bool $relativo = false): string
{
    $fuso = new DateTimeZone(CRM_FUSO);
    $dt = DateTime::createFromFormat('!Y-m-d', substr($data, 0, 10), $fuso);
    if (!$dt) {
        return $data;
    }

    $texto = CRM_DIAS_SEMANA[(int) $dt->format('w')] . ', ' . $dt->format('d/m');
    if ($relativo) {
        $hoje = crmHojeYmd();
        $amanha = (new DateTime($hoje, $fuso))->modify('+1 day')->format('Y-m-d');
        if ($dt->format('Y-m-d') === $hoje) {
            return 'hoje (' . $texto . ')';
        }
        if ($dt->format('Y-m-d') === $amanha) {
            return 'amanhã (' . $texto . ')';
        }
    }

    return $texto;
}

/** "20h" ou "20h30". */
function crmHoraFalada(string $hora): string
{
    if (!preg_match('/^(\d{1,2}):(\d{2})/', $hora, $m)) {
        return $hora;
    }

    return (int) $m[1] . 'h' . ($m[2] !== '00' ? $m[2] : '');
}

/** "sábado, 06/12, às 20h, para 6 pessoas, na Churrascaria Pampulha". */
function crmTextoReserva(array $reserva): string
{
    $pessoas = (int) $reserva['pessoas'];

    return crmDataExtenso((string) $reserva['data_reserva']) . ', às ' . crmHoraFalada((string) $reserva['hora_reserva'])
        . ', para ' . $pessoas . ($pessoas === 1 ? ' pessoa' : ' pessoas')
        . ', na ' . ($reserva['churrascaria'] ?: CRM_CHURRASCARIA_PADRAO);
}

function crmPrimeiroNome(string $nome): string
{
    $nome = trim($nome);
    if ($nome === '' || preg_match('/^[\d\s()+\-.]+$/', $nome) || str_starts_with($nome, '@')) {
        return '';
    }

    $primeiro = preg_split('/\s+/u', $nome)[0];
    // "JOÃO" ou "joão" viram "João".
    if ($primeiro === mb_strtoupper($primeiro, 'UTF-8') || $primeiro === mb_strtolower($primeiro, 'UTF-8')) {
        $primeiro = mb_convert_case($primeiro, MB_CASE_TITLE, 'UTF-8');
    }

    return $primeiro;
}

function crmSaudacao(?DateTime $agora = null): string
{
    $hora = (int) ($agora ?? crmAgoraDt())->format('G');
    if ($hora >= 5 && $hora < 12) {
        return 'Bom dia';
    }

    return $hora >= 12 && $hora < 18 ? 'Boa tarde' : 'Boa noite';
}

/**
 * Valores para as {variáveis} dos textos e para as variáveis dos modelos ({{1}}, {{2}}...).
 * $reserva é a reserva em questão (lembrete) ou a próxima do cliente.
 */
function crmContexto(?array $conversa, ?array $cliente, ?array $reserva, array $autor = []): array
{
    $nome = trim((string) ($cliente['nome'] ?? ''));
    if ($nome === '' && $reserva !== null) {
        $nome = trim((string) $reserva['nome_cliente']);
    }
    if ($nome === '' && $conversa !== null) {
        $nome = trim((string) ($conversa['nome_contato'] ?? ''));
    }

    $contexto = [
        'primeiro_nome' => crmPrimeiroNome($nome),
        'nome' => $nome,
        'nome_completo' => $nome,
        'saudacao' => crmSaudacao(),
        'churrascaria' => (string) ($reserva['churrascaria'] ?? $cliente['churrascaria'] ?? CRM_CHURRASCARIA_PADRAO),
        'atendente' => crmPrimeiroNome((string) ($autor['nome'] ?? '')),
        'data' => '',
        'dia_semana' => '',
        'data_extenso' => '',
        'data_reserva' => '',
        'hora' => '',
        'hora_reserva' => '',
        'pessoas' => '',
        'proxima_reserva' => '',
    ];

    if ($reserva !== null) {
        $data = (string) $reserva['data_reserva'];
        $dt = DateTime::createFromFormat('!Y-m-d', substr($data, 0, 10), new DateTimeZone(CRM_FUSO));
        $contexto['data'] = $dt ? $dt->format('d/m') : $data;
        $contexto['dia_semana'] = $dt ? CRM_DIAS_SEMANA[(int) $dt->format('w')] : '';
        $contexto['data_extenso'] = crmDataExtenso($data);
        $contexto['data_reserva'] = $contexto['data_extenso'];
        $contexto['hora'] = crmHoraFalada((string) $reserva['hora_reserva']);
        $contexto['hora_reserva'] = $contexto['hora'];
        $contexto['pessoas'] = (string) (int) $reserva['pessoas'];
        $contexto['proxima_reserva'] = crmTextoReserva($reserva);
    }

    return $contexto;
}

function crmClienteDaConversa(PDO $pdo, array $conversa): ?array
{
    return !empty($conversa['cliente_id']) ? crmBuscarCliente($pdo, (int) $conversa['cliente_id']) : null;
}

// ── Reservas do telefone ────────────────────────────────────────────────────────

/** Reservas com o mesmo telefone (DDD + 8 últimos dígitos), da mais nova para a mais antiga. */
function crmReservasDoTelefone(PDO $pdo, string $telefone, int $limite = 300): array
{
    $chave = crmChaveTelefone($telefone);
    if ($chave === null) {
        return [];
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT * FROM reservas WHERE RIGHT(' . crmSqlDigitos('telefone') . ', 8) = ?
             ORDER BY data_reserva DESC, hora_reserva DESC LIMIT ' . (int) $limite
        );
        $stmt->execute([substr($chave, -8)]);
    } catch (PDOException $e) {
        return [];
    }

    return array_values(array_filter(
        $stmt->fetchAll(PDO::FETCH_ASSOC),
        fn ($reserva) => crmChaveTelefone((string) $reserva['telefone']) === $chave
    ));
}

/**
 * Resumo para a ficha: próximas reservas (hoje em diante, da mais perto para a mais longe), anteriores,
 * total, faltas (marcado "não veio"), canceladas, última visita e valor das reservas que aconteceram.
 */
function crmResumoReservas(array $reservas): array
{
    $hoje = crmHojeYmd();
    $resumo = ['total' => count($reservas), 'faltas' => 0, 'canceladas' => 0, 'ultima_visita' => null, 'valor' => 0.0, 'proximas' => [], 'anteriores' => []];

    foreach ($reservas as $reserva) {
        $data = (string) $reserva['data_reserva'];
        if ($reserva['status_reserva'] !== 'Reservado') {
            $resumo['canceladas']++;
            if ($data < $hoje) {
                $resumo['anteriores'][] = $reserva;
            }
            continue;
        }
        if ($data >= $hoje) {
            $resumo['proximas'][] = $reserva;
            continue;
        }

        $resumo['anteriores'][] = $reserva;
        if ($reserva['pessoas_compareceram'] !== null && (int) $reserva['pessoas_compareceram'] === 0) {
            $resumo['faltas']++;
            continue;
        }
        $resumo['valor'] += (float) $reserva['valor'];
        if ($resumo['ultima_visita'] === null || $data > $resumo['ultima_visita']) {
            $resumo['ultima_visita'] = $data;
        }
    }

    usort($resumo['proximas'], fn ($a, $b) => strcmp($a['data_reserva'] . $a['hora_reserva'], $b['data_reserva'] . $b['hora_reserva']));

    return $resumo;
}

/**
 * Próxima reserva (status Reservado, de hoje até $dias à frente) de cada telefone, pela chave do telefone.
 * Usado nos selos da lista de conversas ("Reserva amanhã 20h").
 */
function crmMapaReservasProximas(PDO $pdo, int $dias = 7): array
{
    $hoje = crmAgoraDt();
    try {
        $stmt = $pdo->prepare(
            "SELECT id, nome_cliente, telefone, churrascaria, data_reserva, hora_reserva, pessoas, confirmacao
             FROM reservas WHERE status_reserva = 'Reservado' AND data_reserva BETWEEN ? AND ?
             ORDER BY data_reserva, hora_reserva"
        );
        $stmt->execute([$hoje->format('Y-m-d'), (clone $hoje)->modify('+' . $dias . ' days')->format('Y-m-d')]);
    } catch (PDOException $e) {
        return [];
    }

    $mapa = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $reserva) {
        $chave = crmChaveTelefone((string) $reserva['telefone']);
        if ($chave !== null && !isset($mapa[$chave])) {
            $mapa[$chave] = $reserva;
        }
    }

    return $mapa;
}

/** "hoje 20h", "amanhã 20h" ou "06/12 20h". */
function crmQuandoReserva(array $reserva): string
{
    $fuso = new DateTimeZone(CRM_FUSO);
    $hoje = crmHojeYmd();
    $amanha = (new DateTime($hoje, $fuso))->modify('+1 day')->format('Y-m-d');
    $data = (string) $reserva['data_reserva'];
    $dia = $data === $hoje ? 'hoje' : ($data === $amanha ? 'amanhã' : crmDataCurta($data));

    return $dia . ' ' . crmHoraFalada((string) $reserva['hora_reserva']);
}

// ── Aniversário ─────────────────────────────────────────────────────────────────

function crmDataAniversario(int $ano, int $mes, int $dia, DateTimeZone $fuso): DateTime
{
    if ($mes === 2 && $dia === 29 && !checkdate(2, 29, $ano)) {
        $dia = 28; // nascido em 29/02 comemora em 28/02 nos anos comuns
    }

    return new DateTime(sprintf('%04d-%02d-%02d', $ano, $mes, $dia), $fuso);
}

/**
 * Próximo aniversário a partir de hoje: ['dias' => 0 (hoje) a 365, 'data' => 'dd/mm', 'idade' => ?int
 * (a que vai fazer, só quando o ano de nascimento é plausível), 'proximo' => 'Y-m-d']. Null sem data.
 */
function crmAniversario(?string $nascimento, ?DateTime $hoje = null): ?array
{
    if ($nascimento === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $nascimento, $m)) {
        return null;
    }

    $mes = (int) $m[2];
    $dia = (int) $m[3];
    if (!checkdate($mes, $dia, 2024)) {
        return null;
    }

    $fuso = new DateTimeZone(CRM_FUSO);
    $hoje = $hoje !== null ? (clone $hoje)->setTimezone($fuso)->setTime(0, 0) : crmAgoraDt()->setTime(0, 0);
    $ano = (int) $hoje->format('Y');
    $proximo = crmDataAniversario($ano, $mes, $dia, $fuso);
    if ($proximo < $hoje) {
        $proximo = crmDataAniversario($ano + 1, $mes, $dia, $fuso);
    }

    $idade = (int) $proximo->format('Y') - (int) $m[1];

    return [
        'dias' => (int) $hoje->diff($proximo)->days,
        'data' => sprintf('%02d/%02d', $dia, $mes),
        'idade' => $idade >= 1 && $idade <= 110 ? $idade : null,
        'proximo' => $proximo->format('Y-m-d'),
    ];
}

/** "Aniversário hoje", "Aniversário amanhã", "Aniversário em 3 dias" ou "Aniversário 15/12". */
function crmTextoAniversario(array $aniversario): string
{
    if ($aniversario['dias'] === 0) {
        return 'Aniversário hoje';
    }
    if ($aniversario['dias'] === 1) {
        return 'Aniversário amanhã';
    }

    return $aniversario['dias'] <= 7 ? 'Aniversário em ' . $aniversario['dias'] . ' dias' : 'Aniversário ' . $aniversario['data'];
}

// ── Sugestão de reserva a partir da conversa ────────────────────────────────────

const CRM_NUMEROS_ESCRITOS = [
    'um' => 1, 'uma' => 1, 'dois' => 2, 'duas' => 2, 'tres' => 3, 'quatro' => 4, 'cinco' => 5, 'seis' => 6, 'sete' => 7,
    'oito' => 8, 'nove' => 9, 'dez' => 10, 'onze' => 11, 'doze' => 12, 'treze' => 13, 'quatorze' => 14, 'catorze' => 14,
    'quinze' => 15, 'dezesseis' => 16, 'dezessete' => 17, 'dezoito' => 18, 'dezenove' => 19, 'vinte' => 20, 'trinta' => 30,
    'quarenta' => 40, 'cinquenta' => 50,
];

/** Minúsculas e sem acento, mas mantendo dígitos, ":" e "/" (para "20:30" e "06/12"). */
function crmTextoSemAcento(string $texto): string
{
    return strtr(mb_strtolower($texto, 'UTF-8'), [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o',
        'õ' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c',
    ]);
}

/**
 * Lê as últimas mensagens do cliente e sugere data, hora, número de pessoas e tipo para o formulário
 * de reserva ("sábado às 20h para 6 pessoas", "amanhã 12:30, somos 4", "dia 15 às 8 da noite").
 * É só sugestão: a pessoa confere antes de salvar. $textos: da mais antiga para a mais nova.
 * Devolve ['data' => ?Y-m-d, 'hora' => ?H:i, 'pessoas' => ?int, 'tipo' => ?string, 'trecho' => ?string].
 */
function crmSugestaoReserva(array $textos, ?DateTime $agora = null): array
{
    $agora = $agora !== null ? clone $agora : crmAgoraDt();
    $sugestao = ['data' => null, 'hora' => null, 'pessoas' => null, 'tipo' => null, 'trecho' => null];

    foreach (array_reverse($textos) as $textoOriginal) {
        $texto = crmTextoSemAcento((string) $textoOriginal);
        $achou = false;

        if ($sugestao['pessoas'] === null && ($pessoas = crmSugerirPessoas($texto)) !== null) {
            $sugestao['pessoas'] = $pessoas;
            $achou = true;
        }
        if ($sugestao['hora'] === null && ($hora = crmSugerirHora($texto)) !== null) {
            $sugestao['hora'] = $hora;
            $achou = true;
        }
        if ($sugestao['data'] === null && ($data = crmSugerirData($texto, $agora)) !== null) {
            $sugestao['data'] = $data;
            $achou = true;
        }
        if ($sugestao['tipo'] === null && ($tipo = crmSugerirTipo($texto)) !== null) {
            $sugestao['tipo'] = $tipo;
            $achou = true;
        }
        if ($achou && $sugestao['trecho'] === null) {
            $sugestao['trecho'] = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $textoOriginal) ?? ''), 0, 140);
        }
    }

    return $sugestao;
}

function crmSugerirPessoas(string $texto): ?int
{
    $escritos = implode('|', array_keys(CRM_NUMEROS_ESCRITOS));
    $padroes = [
        '/\b(\d{1,3})\s*(?:pessoas?|pax|lugares|adultos|convidados)\b/',
        '/\b(?:mesa|reserva|lugar)\s+(?:para|pra|p\/)\s*(\d{1,3})\b(?!\s*(?:h\b|:|\/|horas?))/',
        '/\b(?:somos|seremos|sera(?:o)?|estaremos em|vamos em)\s+(\d{1,3})\b(?!\s*(?:h\b|:|\/|horas?))/',
        '/\b(' . $escritos . ')\s+(?:pessoas?|adultos|convidados)\b/',
        '/\b(?:mesa|reserva)\s+(?:para|pra)\s+(' . $escritos . ')\b/',
        '/\b(?:somos|seremos|estaremos em|vamos em)\s+(' . $escritos . ')\b/',
    ];

    foreach ($padroes as $padrao) {
        if (preg_match($padrao, $texto, $m)) {
            $valor = ctype_digit($m[1]) ? (int) $m[1] : (CRM_NUMEROS_ESCRITOS[$m[1]] ?? 0);
            if ($valor >= 1 && $valor <= 500) {
                return $valor;
            }
        }
    }

    if (preg_match('/\b(?:um casal|eu e (?:minha|meu) (?:esposa|esposo|marido|mulher|namorada|namorado|noiva|noivo))\b/', $texto)) {
        return 2;
    }

    return null;
}

function crmSugerirHora(string $texto): ?string
{
    if (preg_match('/\bmeio[\s-]dia(?:\s+e\s+meia)?\b/', $texto, $m)) {
        return str_contains($m[0], 'meia') ? '12:30' : '12:00';
    }

    $hora = null;
    $minuto = 0;
    if (preg_match('/\b([01]?\d|2[0-3])\s*(?::|h)\s*([0-5]\d)?(?!\d)/', $texto, $m, PREG_OFFSET_CAPTURE)) {
        $hora = (int) $m[1][0];
        $minuto = isset($m[2]) && $m[2][0] !== '' ? (int) $m[2][0] : 0;
        $depois = substr($texto, $m[0][1] + strlen($m[0][0]), 25);
    } elseif (preg_match('/\b(?:as|a partir das|umas|lá pelas|la pelas)\s+([01]?\d|2[0-3])(?:\s+e\s+(meia|\d{2}))?\b(?!\s*(?:pessoas?|\/))/', $texto, $m, PREG_OFFSET_CAPTURE)) {
        $hora = (int) $m[1][0];
        $minuto = isset($m[2]) && $m[2][0] !== '' ? ($m[2][0] === 'meia' ? 30 : (int) $m[2][0]) : 0;
        $depois = substr($texto, $m[0][1] + strlen($m[0][0]), 25);
    } elseif (preg_match('/\b([01]?\d|2[0-3])\s*(?:horas?|hrs?)\b/', $texto, $m, PREG_OFFSET_CAPTURE)) {
        $hora = (int) $m[1][0];
        $depois = substr($texto, $m[0][1] + strlen($m[0][0]), 25);
    }

    if ($hora === null || $minuto > 59) {
        return null;
    }

    // "8 da noite", "3 da tarde"; e, numa churrascaria, "às 8" quase sempre é 20h.
    $manha = preg_match('/^\s*(?:da|de)\s+manha/', $depois ?? '');
    if ($hora >= 1 && $hora <= 11 && preg_match('/^\s*(?:da|de|a)\s+(?:noite|tarde)/', $depois ?? '')) {
        $hora += 12;
    } elseif ($hora >= 1 && $hora <= 9 && !$manha) {
        $hora += 12;
    }

    return sprintf('%02d:%02d', $hora % 24, $minuto);
}

function crmSugerirData(string $texto, DateTime $agora): ?string
{
    $hoje = (clone $agora)->setTime(0, 0);

    if (preg_match('/\bdepois de amanha\b/', $texto)) {
        return (clone $hoje)->modify('+2 days')->format('Y-m-d');
    }
    if (preg_match('/\bamanha\b/', $texto)) {
        return (clone $hoje)->modify('+1 day')->format('Y-m-d');
    }
    if (preg_match('/\b(?:hoje|hj)\b/', $texto)) {
        return $hoje->format('Y-m-d');
    }

    // 06/12, 6/12/2026, 06/12/26
    if (preg_match('/\b(\d{1,2})\/(\d{1,2})(?:\/(\d{2,4}))?\b/', $texto, $m)) {
        $dia = (int) $m[1];
        $mes = (int) $m[2];
        $ano = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : (int) $hoje->format('Y');
        $ano = $ano < 100 ? 2000 + $ano : $ano;
        if (checkdate($mes, $dia, $ano)) {
            $data = new DateTime(sprintf('%04d-%02d-%02d', $ano, $mes, $dia), $hoje->getTimezone());
            if (!isset($m[3]) && $data < (clone $hoje)->modify('-1 day')) {
                $data->modify('+1 year');
            }

            return $data->format('Y-m-d');
        }
    }

    // "15 de dezembro"
    $meses = array_map('crmTextoSemAcento', array_slice(CRM_MESES, 1));
    if (preg_match('/\b(\d{1,2})\s+de\s+(' . implode('|', $meses) . ')\b/', $texto, $m)) {
        $mes = array_search($m[2], $meses, true) + 1;
        $ano = (int) $hoje->format('Y');
        if (checkdate($mes, (int) $m[1], $ano)) {
            $data = new DateTime(sprintf('%04d-%02d-%02d', $ano, $mes, (int) $m[1]), $hoje->getTimezone());
            if ($data < $hoje) {
                $data->modify('+1 year');
            }

            return $data->format('Y-m-d');
        }
    }

    // "dia 15": o próximo dia 15 (este mês ou o seguinte)
    if (preg_match('/\bdia\s+(\d{1,2})\b(?!\s*(?:\/|de\s))/', $texto, $m)) {
        $dia = (int) $m[1];
        $data = clone $hoje;
        for ($i = 0; $i < 3; $i++) {
            $tentativa = (clone $data)->modify('first day of +' . $i . ' month');
            if (checkdate((int) $tentativa->format('n'), $dia, (int) $tentativa->format('Y'))) {
                $tentativa->setDate((int) $tentativa->format('Y'), (int) $tentativa->format('n'), $dia);
                if ($tentativa >= $hoje) {
                    return $tentativa->format('Y-m-d');
                }
            }
        }
    }

    // Dia da semana: o próximo (hoje, se for o mesmo dia; "que vem"/"próximo" pula uma semana se for hoje).
    $dias = ['domingo' => 0, 'segunda' => 1, 'terca' => 2, 'quarta' => 3, 'quinta' => 4, 'sexta' => 5, 'sabado' => 6];
    if (preg_match('/\b(proxim[oa]\s+)?(domingo|segunda|terca|quarta|quinta|sexta|sabado)(?:[\s-]feira)?(\s+que\s+vem)?\b/', $texto, $m)) {
        $alvo = $dias[$m[2]];
        $diferenca = ($alvo - (int) $hoje->format('w') + 7) % 7;
        if ($diferenca === 0 && (!empty($m[1]) || !empty($m[3]))) {
            $diferenca = 7;
        }

        return (clone $hoje)->modify('+' . $diferenca . ' days')->format('Y-m-d');
    }

    return null;
}

function crmSugerirTipo(string $texto): ?string
{
    $tipos = [
        '/\baniversario|niver\b/' => 'Aniversário',
        '/\bcasamento|bodas\b/' => 'Casamento',
        '/\bconfraternizacao|confra\b/' => 'Confraternização',
        '/\breuniao|corporativ|empresa\b/' => 'Reunião de negócios',
    ];
    foreach ($tipos as $padrao => $tipo) {
        if (preg_match($padrao, $texto)) {
            return $tipo;
        }
    }

    return null;
}

// ── Criar, confirmar e cancelar reserva pelo CRM ────────────────────────────────

function crmValorBr(string $valor): float
{
    $limpo = preg_replace('/[^0-9,.]/', '', $valor) ?? '';
    if (str_contains($limpo, ',')) {
        $limpo = str_replace(['.', ','], ['', '.'], $limpo);
    }

    return round((float) $limpo, 2);
}

/**
 * Cria a reserva com as mesmas regras do painel (painel-reservas.php, ação "criar"): mesas calculadas,
 * histórico de alterações e cliente salvo/atualizado pelo telefone. Usa funções do auth.php
 * (calcularMesasReserva, salvarClienteAutomatico): só é chamada pelas telas, nunca pelo webhook.
 * Devolve ['ok' => bool, 'erro' => ?string, 'duplicada' => bool, 'id' => ?int, 'reserva' => ?array].
 */
function crmCriarReserva(PDO $pdo, array $dados, array $autor): array
{
    $erro = fn (string $texto, bool $duplicada = false) => ['ok' => false, 'erro' => $texto, 'duplicada' => $duplicada, 'id' => null, 'reserva' => null];

    $nome = trim(mb_substr(crmLimparTexto((string) ($dados['nome'] ?? ''), 200), 0, 100));
    $telefone = trim(mb_substr((string) ($dados['telefone'] ?? ''), 0, 20));
    $churrascaria = (string) ($dados['churrascaria'] ?? '');
    $tipo = trim((string) ($dados['tipo_reserva'] ?? ''));
    $data = (string) ($dados['data'] ?? '');
    $hora = crmHoraValida((string) ($dados['hora'] ?? ''));
    $pessoas = (int) ($dados['pessoas'] ?? 0);
    $confirmacao = ($dados['confirmacao'] ?? 'Pendente') === 'Confirmado' ? 'Confirmado' : 'Pendente';
    $observacao = trim(mb_substr(crmLimparTexto((string) ($dados['observacao'] ?? ''), 255), 0, 255));
    $nascimento = (string) ($dados['data_nascimento'] ?? '');
    $nascimento = preg_match('/^\d{4}-\d{2}-\d{2}$/', $nascimento) && checkdate((int) substr($nascimento, 5, 2), (int) substr($nascimento, 8, 2), (int) substr($nascimento, 0, 4))
        ? $nascimento : null;

    $dataDt = DateTime::createFromFormat('!Y-m-d', $data, new DateTimeZone(CRM_FUSO));
    if ($nome === '') {
        return $erro('Informe o nome do cliente.');
    }
    if (crmChaveTelefone($telefone) === null) {
        return $erro('Informe o telefone com DDD.');
    }
    if (!function_exists('churrascariaReservaValida') || !churrascariaReservaValida($churrascaria)) {
        return $erro('Escolha a churrascaria.');
    }
    if (!$dataDt || $dataDt->format('Y-m-d') !== $data) {
        return $erro('Informe a data da reserva.');
    }
    if ($data < crmHojeYmd()) {
        return $erro('A data da reserva já passou.');
    }
    if ($hora === null) {
        return $erro('Informe o horário (ex.: 20:00).');
    }
    if ($pessoas < 1 || $pessoas > 500) {
        return $erro('Informe o número de pessoas.');
    }
    if ($tipo !== '') {
        $existeTipo = $pdo->prepare('SELECT 1 FROM tipos_reserva WHERE nome = ?');
        $existeTipo->execute([$tipo]);
        if (!$existeTipo->fetchColumn()) {
            $tipo = '';
        }
    }

    // Mesmo telefone do cadastro, para não criar um segundo cliente com o número escrito de outro jeito.
    $cliente = crmBuscarClientePorTelefone($pdo, $telefone);
    if ($cliente !== null) {
        $telefone = (string) $cliente['telefone'];
    } else {
        $digitos = crmSoDigitos($telefone);
        $telefone = crmTelefoneExibicao(strlen($digitos) <= 11 ? '55' . $digitos : $digitos);
    }

    if (empty($dados['forcar'])) {
        foreach (crmReservasDoTelefone($pdo, $telefone, 50) as $existente) {
            if ($existente['data_reserva'] === $data && $existente['status_reserva'] === 'Reservado') {
                return $erro('Este cliente já tem reserva em ' . crmDataCurta($data) . ' às ' . crmHoraFalada((string) $existente['hora_reserva'])
                    . '. Marque "Criar mesmo assim" se for outra reserva.', true);
            }
        }
    }

    $pdo->prepare(
        'INSERT INTO reservas (nome_cliente, telefone, churrascaria, tipo_reserva, data_pedido, data_reserva, hora_reserva, pessoas, mesas_alocadas, valor, status_reserva, confirmacao, observacao, funcionario_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $nome,
        $telefone,
        $churrascaria,
        $tipo !== '' ? $tipo : null,
        crmHojeYmd(),
        $data,
        $hora . ':00',
        $pessoas,
        calcularMesasReserva($pdo, $churrascaria, $pessoas),
        crmValorBr((string) ($dados['valor'] ?? '0')),
        'Reservado',
        $confirmacao,
        $observacao !== '' ? $observacao : null,
        (int) $autor['id'],
    ]);
    $reservaId = (int) $pdo->lastInsertId(); // antes de gravar o cliente, que também faz INSERT

    $reserva = historicoBuscarRegistro($pdo, 'reserva', $reservaId);
    registrarHistorico($pdo, 'reserva', $reservaId, 'criou', historicoDescrever('reserva', $reserva) . ' (pelo CRM)', null, $reserva);
    salvarClienteAutomatico($pdo, $nome, $telefone, $nascimento, $churrascaria); // sem data: mantém a do cadastro
    crmMapaClientesPorChave($pdo, true);
    Logger::audit('reserva_criada', ['reserva_id' => $reservaId, 'churrascaria' => $churrascaria, 'pessoas' => $pessoas, 'origem' => 'crm']);

    return ['ok' => true, 'erro' => null, 'duplicada' => false, 'id' => $reservaId, 'reserva' => $reserva];
}

/**
 * Confirma ou cancela uma reserva (pela ficha do CRM ou pelo botão do lembrete), com histórico.
 * $autor = ['id' => ?int, 'nome' => string]. Devolve ['ok' => bool, 'erro' => ?string, 'mudou' => bool, 'reserva' => ?array].
 */
function crmAlterarReserva(PDO $pdo, int $reservaId, string $acao, array $autor, string $origem): array
{
    $antes = historicoBuscarRegistro($pdo, 'reserva', $reservaId);
    if ($antes === null) {
        return ['ok' => false, 'erro' => 'Reserva não encontrada.', 'mudou' => false, 'reserva' => null];
    }

    if ($acao === 'confirmar') {
        if ($antes['status_reserva'] !== 'Reservado') {
            return ['ok' => false, 'erro' => 'Esta reserva está cancelada.', 'mudou' => false, 'reserva' => $antes];
        }
        if ($antes['confirmacao'] === 'Confirmado') {
            return ['ok' => true, 'erro' => null, 'mudou' => false, 'reserva' => $antes];
        }
        $pdo->prepare("UPDATE reservas SET confirmacao = 'Confirmado' WHERE id = ?")->execute([$reservaId]);
    } elseif ($acao === 'cancelar') {
        if ($antes['status_reserva'] === 'Cancelado') {
            return ['ok' => true, 'erro' => null, 'mudou' => false, 'reserva' => $antes];
        }
        $pdo->prepare("UPDATE reservas SET status_reserva = 'Cancelado' WHERE id = ?")->execute([$reservaId]);
    } else {
        return ['ok' => false, 'erro' => 'Ação inválida.', 'mudou' => false, 'reserva' => $antes];
    }

    $depois = historicoBuscarRegistro($pdo, 'reserva', $reservaId);
    registrarHistorico($pdo, 'reserva', $reservaId, 'editou', historicoDescrever('reserva', $depois) . ' (' . $origem . ')', $antes, $depois, [], $autor);
    Logger::audit($acao === 'confirmar' ? 'reserva_confirmada' : 'reserva_cancelada', ['reserva_id' => $reservaId, 'origem' => $origem]);

    return ['ok' => true, 'erro' => null, 'mudou' => true, 'reserva' => $depois];
}

/** O que o botão do lembrete quer dizer, pelo texto dele: 'confirmar', 'cancelar', 'alterar' ou null. */
function crmIntencaoBotao(string $texto): ?string
{
    $t = ' ' . crmNormalizarTexto($texto) . ' ';
    if (trim($t) === '') {
        return null;
    }
    if (preg_match('/ (cancel\w*|desmarc\w*|nao vou|nao poderei|nao podemos|nao consigo|nao conseguirei|nao vamos) /', $t)) {
        return 'cancelar';
    }
    if (preg_match('/ (remarc\w*|alterar|mudar|trocar|reagendar|outro horario|outra data) /', $t)) {
        return 'alterar';
    }
    if (preg_match('/ (confirm\w*|sim|vou|vamos|estarei|estaremos|ok|certo|presenca) /', $t)) {
        return 'confirmar';
    }

    return null;
}

/**
 * Clique num botão do lembrete (payload "crm:reserva:<id>:<botão>", posto por crmEnviarTemplate).
 * Confirmar: confirma a reserva (se a confirmação automática estiver ligada) e agradece.
 * Cancelar: avisa a equipe (ou cancela sozinho, se ligado) e responde que recebeu.
 * Só mexe em reserva do mesmo telefone da conversa. Devolve true quando o clique foi tratado.
 */
function crmTratarBotaoReserva(PDO $pdo, array $conversa, string $payload, string $textoBotao): bool
{
    if (!preg_match('/^crm:reserva:(\d{1,10}):\d{1,2}$/', $payload, $m)) {
        return false;
    }

    $reservaId = (int) $m[1];
    $reserva = historicoBuscarRegistro($pdo, 'reserva', $reservaId);
    $textoBotao = $textoBotao !== '' ? $textoBotao : 'botão';

    if ($reserva === null || crmChaveTelefone((string) $reserva['telefone']) !== crmChaveTelefone((string) $conversa['contato_externo'])) {
        crmMensagemSistema($pdo, $conversa, 'O contato tocou em "' . $textoBotao . '", mas a reserva do lembrete não foi encontrada (pode ter sido excluída ou trocada de telefone).');

        return true;
    }

    $descricao = crmDataCurta((string) $reserva['data_reserva']) . ' às ' . crmHoraFalada((string) $reserva['hora_reserva']);
    $ativa = $reserva['status_reserva'] === 'Reservado' && $reserva['data_reserva'] >= crmHojeYmd();
    $intencao = crmIntencaoBotao($textoBotao);
    $autorCliente = ['id' => null, 'nome' => CRM_AUTOR_CLIENTE_WHATSAPP];
    $autorCrm = ['id' => null, 'nome' => CRM_AUTOR_AUTOMATICO];
    $contexto = crmContexto($conversa, crmClienteDaConversa($pdo, $conversa), $reserva);

    if ($intencao === 'confirmar') {
        if (!$ativa) {
            crmMensagemSistema($pdo, $conversa, 'O contato tocou em "' . $textoBotao . '", mas a reserva de ' . $descricao . ' está cancelada ou já passou. Confira com ele.');

            return true;
        }
        if (crmAjuste($pdo, 'auto_confirmar_botao') !== '1') {
            crmMensagemSistema($pdo, $conversa, 'O contato pediu para confirmar a reserva de ' . $descricao . '. A confirmação automática está desligada: confirme na ficha.');

            return true;
        }

        $resultado = crmAlterarReserva($pdo, $reservaId, 'confirmar', $autorCliente, 'confirmada pelo cliente no WhatsApp');
        if (!$resultado['mudou']) {
            crmMensagemSistema($pdo, $conversa, 'O contato tocou em "' . $textoBotao . '" de novo: a reserva de ' . $descricao . ' já estava confirmada.');
        } else {
            crmMensagemSistema($pdo, $conversa, 'Reserva de ' . $descricao . ' confirmada pelo cliente no botão do lembrete (já está "Confirmado" no painel).');
            $texto = crmPreencherTexto(crmAjuste($pdo, 'texto_confirmado'), $contexto);
            if ($texto !== '') {
                crmEnviarTexto($pdo, crmBuscarConversa($pdo, (int) $conversa['id']), $texto, $autorCrm, ['automatica' => true, 'reserva_id' => $reservaId]);
            }
        }
        // Nada para a equipe responder: sai de "Aguardando" e de "Não lidas".
        $pdo->prepare('UPDATE crm_conversas SET ultima_msg_equipe_em = ?, nao_lidas = 0 WHERE id = ?')->execute([crmAgora(), $conversa['id']]);

        return true;
    }

    if ($intencao === 'cancelar') {
        if ($ativa && crmAjuste($pdo, 'auto_cancelar_botao') === '1') {
            crmAlterarReserva($pdo, $reservaId, 'cancelar', $autorCliente, 'cancelada pelo cliente no WhatsApp');
            crmMensagemSistema($pdo, $conversa, 'Reserva de ' . $descricao . ' cancelada pelo cliente no botão do lembrete.');
        } elseif ($ativa) {
            crmMensagemSistema($pdo, $conversa, 'ATENÇÃO: o cliente pediu para CANCELAR a reserva de ' . $descricao . '. Confira e cancele na ficha (botão "Cancelar").');
        } else {
            crmMensagemSistema($pdo, $conversa, 'O contato tocou em "' . $textoBotao . '" (reserva de ' . $descricao . ', que já está cancelada ou passou).');

            return true;
        }
        $texto = crmPreencherTexto(crmAjuste($pdo, 'texto_cancelamento'), $contexto);
        if ($texto !== '') {
            crmEnviarTexto($pdo, crmBuscarConversa($pdo, (int) $conversa['id']), $texto, $autorCrm, ['automatica' => true, 'reserva_id' => $reservaId]);
        }

        return true;
    }

    crmMensagemSistema($pdo, $conversa, 'O contato tocou em "' . $textoBotao . '" no lembrete da reserva de ' . $descricao . '. Responda por aqui.');

    return true;
}
