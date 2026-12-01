<?php
// Respostas sugeridas por IA a partir do histórico da conversa e do cardápio/informações da casa.
// - Opcional e desligada por padrão (tem custo por uso na API da Anthropic).
// - A chave ANTHROPIC_API_KEY fica no config.php (fora da public_html), nunca no banco.
// - Nunca envia mensagem sozinha: devolve 2 a 3 sugestões clicáveis para o atendente revisar e enviar.
// - Registra o uso (tokens de entrada e saída) em crm_ia_usos e respeita o limite diário (ia_limite_dia).

const CRM_IA_MODELO_PADRAO = 'claude-haiku-4-5-20251001';

function crmIaConfigurada(): bool
{
    return crmConfig()['ia_chave'] !== '';
}

function crmIaModelo(): string
{
    $modelo = trim(crmConfig()['ia_modelo']);

    return $modelo !== '' ? $modelo : CRM_IA_MODELO_PADRAO;
}

function crmIaAtiva(PDO $pdo): bool
{
    return crmIaConfigurada() && crmAjuste($pdo, 'ia_ativa') === '1';
}

function crmIaUsosHoje(PDO $pdo): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM crm_ia_usos WHERE criado_em >= ?');
    $stmt->execute([crmHojeYmd() . ' 00:00:00']);

    return (int) $stmt->fetchColumn();
}

function crmIaResumoMes(PDO $pdo, string $anoMes): array
{
    $inicio = $anoMes . '-01 00:00:00';
    $fim = (new DateTime($inicio, new DateTimeZone(CRM_FUSO)))->modify('+1 month')->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) AS pedidos, COALESCE(SUM(ok = 1), 0) AS ok,
                COALESCE(SUM(tokens_entrada), 0) AS entrada, COALESCE(SUM(tokens_saida), 0) AS saida
         FROM crm_ia_usos WHERE criado_em >= ? AND criado_em < ?'
    );
    $stmt->execute([$inicio, $fim]);
    $linha = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    return [
        'pedidos' => (int) ($linha['pedidos'] ?? 0),
        'ok' => (int) ($linha['ok'] ?? 0),
        'entrada' => (int) ($linha['entrada'] ?? 0),
        'saida' => (int) ($linha['saida'] ?? 0),
    ];
}

/**
 * Gera 2 a 3 sugestões de resposta para a conversa atual, usando as últimas mensagens,
 * os dados de reservas/orçamentos do cliente e as informações/cardápio configurados em Ajustes do CRM.
 * Devolve ['ok' => bool, 'sugestoes' => [['titulo' => string, 'texto' => string], ...], 'erro' => ?string].
 */
function crmIaSugerir(PDO $pdo, array $conversa, ?array $cliente, array $resumoReservas, array $oportunidades, array $autor, string $instrucao = ''): array
{
    $falha = fn (string $erro) => ['ok' => false, 'sugestoes' => [], 'erro' => $erro];

    if (!crmIaConfigurada()) {
        return $falha('Configure ANTHROPIC_API_KEY no config.php para usar sugestões por IA.');
    }
    if (crmAjuste($pdo, 'ia_ativa') !== '1') {
        return $falha('As sugestões por IA estão desligadas. Ligue em Ajustes do CRM > IA.');
    }
    if (!function_exists('curl_init')) {
        return $falha('O servidor não tem cURL para consultar a IA.');
    }

    $limiteDia = max(1, min(2000, (int) (crmAjuste($pdo, 'ia_limite_dia') ?: 100)));
    if (crmIaUsosHoje($pdo) >= $limiteDia) {
        return $falha('Limite diário de ' . $limiteDia . ' sugestão(ões) por IA atingido hoje. Ajuste em Ajustes do CRM > IA.');
    }

    // Últimas 12 mensagens da conversa (sem notas internas de outros contextos sensíveis).
    $stmt = $pdo->prepare(
        "SELECT direcao, tipo, corpo, midia_tipo, criado_em FROM crm_mensagens
         WHERE conversa_id = ? AND tipo NOT IN ('sistema') AND status <> 'falhou'
         ORDER BY id DESC LIMIT 12"
    );
    $stmt->execute([(int) $conversa['id']]);
    $ultimas = array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));

    $historico = [];
    foreach ($ultimas as $m) {
        $quem = $m['tipo'] === 'nota' ? 'Nota interna' : ($m['direcao'] === 'entrada' ? 'Cliente' : 'Equipe');
        $conteudo = trim((string) ($m['corpo'] ?? ''));
        if ($m['tipo'] === 'midia') {
            $rotulo = CRM_MIDIA_ROTULOS[$m['midia_tipo'] ?? ''] ?? 'Arquivo';
            $conteudo = '[' . $rotulo . ']' . ($conteudo !== '' ? ' ' . $conteudo : '');
        }
        if ($conteudo !== '') {
            $historico[] = $quem . ' (' . substr((string) $m['criado_em'], 11, 5) . '): ' . mb_substr($conteudo, 0, 500);
        }
    }

    $infoCasa = trim(crmAjuste($pdo, 'ia_informacoes'));
    $contextoCliente = [];
    $nomeContato = crmPrimeiroNome((string) ($cliente['nome'] ?? $conversa['nome_contato'] ?? ''));
    if ($nomeContato !== '') {
        $contextoCliente[] = 'Primeiro nome do cliente: ' . $nomeContato;
    }
    if (!empty($cliente['churrascaria'])) {
        $contextoCliente[] = 'Unidade habitual: ' . $cliente['churrascaria'];
    }
    $aniv = crmAniversario($cliente['data_nascimento'] ?? null);
    if ($aniv !== null && $aniv['dias'] <= 15) {
        $contextoCliente[] = 'Aniversário: ' . crmTextoAniversario($aniv) . ' (' . $aniv['data'] . ')';
    }
    if (!empty($resumoReservas['proximas'])) {
        $prox = $resumoReservas['proximas'][0];
        $contextoCliente[] = 'Próxima reserva: ' . crmTextoReserva($prox) . ' (' . $prox['confirmacao'] . ')';
    }
    foreach (array_slice($oportunidades, 0, 2) as $op) {
        if (in_array($op['etapa'], CRM_FUNIL_ETAPAS_ABERTAS, true)) {
            $contextoCliente[] = 'Orçamento aberto no funil (' . CRM_FUNIL_ETAPAS[$op['etapa']] . '): ' . crmFunilDescricao($op);
        }
    }

    $sistema = "Você é um assistente de atendimento pelo WhatsApp/Instagram da Churrascaria Pampulha e Casarão Itaú.\n"
        . "Sua função é sugerir 3 opções curtas e naturais de resposta em português do Brasil para o atendente revisar e enviar.\n"
        . "Regras obrigatórias:\n"
        . "- Nunca invente preços, horários, endereços, promoções ou disponibilidade de mesas que não estejam nas informações da casa abaixo.\n"
        . "- Se faltar alguma informação para responder (ex.: preço não informado), diga educadamente que vai confirmar ou peça os dados necessários.\n"
        . "- Seja cordial, direto e humano (estilo WhatsApp, sem texto robótico longo).\n"
        . "- Responda APENAS com um JSON válido neste formato exato:\n"
        . '{"sugestoes":[{"titulo":"Curta","texto":"..."},{"titulo":"Completa","texto":"..."},{"titulo":"Alternativa","texto":"..."}]}';

    $usuario = "Data e hora atual: " . crmAgoraDt()->format('d/m/Y H:i') . " (" . CRM_DIAS_SEMANA[(int) crmAgoraDt()->format('w')] . ").\n"
        . "Canal: " . (CRM_CANAIS[$conversa['canal']] ?? $conversa['canal']) . ".\n\n"
        . "=== INFORMAÇÕES DA CHURRASCARIA E CARDÁPIO ===\n"
        . ($infoCasa !== '' ? mb_substr($infoCasa, 0, 4000) : '(Nenhuma informação extra cadastrada ainda — não invente preços, horários ou endereços.)') . "\n\n"
        . "=== DADOS DO CLIENTE ===\n"
        . ($contextoCliente !== [] ? implode("\n", $contextoCliente) : 'Sem cadastro/reserva recente.') . "\n\n"
        . "=== ÚLTIMAS MENSAGENS DA CONVERSA ===\n"
        . ($historico !== [] ? implode("\n", $historico) : '(Nenhuma mensagem ainda.)');

    $instrucao = crmLimparTexto($instrucao, 300);
    if ($instrucao !== '') {
        $usuario .= "\n\n=== ORIENTAÇÃO DO ATENDENTE ===\n" . $instrucao;
    }

    $config = crmConfig();
    $modelo = crmIaModelo();
    $url = $config['ia_base'] . '/v1/messages';

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_POST => true,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'x-api-key: ' . $config['ia_chave'],
            'anthropic-version: 2023-06-01',
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => $modelo,
            'max_tokens' => 600,
            'system' => $sistema,
            'messages' => [['role' => 'user', 'content' => $usuario]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $respostaRaw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    $json = $respostaRaw !== false ? json_decode((string) $respostaRaw, true) : null;
    $tokensEntrada = (int) ($json['usage']['input_tokens'] ?? 0);
    $tokensSaida = (int) ($json['usage']['output_tokens'] ?? 0);

    $okHttp = $status >= 200 && $status < 300 && is_array($json);
    $textoResposta = '';
    if ($okHttp) {
        foreach ($json['content'] ?? [] as $bloco) {
            if (($bloco['type'] ?? '') === 'text') {
                $textoResposta .= (string) ($bloco['text'] ?? '');
            }
        }
    }

    $sugestoes = $okHttp ? crmIaExtrairSugestoes($textoResposta) : [];
    $ok = $okHttp && $sugestoes !== [];

    $pdo->prepare(
        'INSERT INTO crm_ia_usos (conversa_id, funcionario_id, modelo, tokens_entrada, tokens_saida, ok, criado_em)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([(int) $conversa['id'], $autor['id'] ?? null, mb_substr($modelo, 0, 60), $tokensEntrada, $tokensSaida, $ok ? 1 : 0, crmAgora()]);

    if (!$ok) {
        Logger::warn('CRM IA: falha ao gerar sugestões', [
            'action' => 'crm_ia_falhou',
            'http_status' => $status,
            'tipo_erro' => $json['error']['type'] ?? null,
        ]);
        if ($status === 401 || $status === 403) {
            return $falha('A chave da IA (ANTHROPIC_API_KEY) foi recusada. Confira no config.php.');
        }
        if ($status === 429) {
            return $falha('A API da IA atingiu o limite de pedidos. Tente novamente em instantes.');
        }

        return $falha('Não foi possível gerar sugestões de IA agora. Tente novamente.');
    }

    return ['ok' => true, 'sugestoes' => $sugestoes, 'erro' => null];
}

/** Extrai o array de sugestões do texto devolvido pela IA (JSON com ou sem cercas de código; fallback em texto puro). */
function crmIaExtrairSugestoes(string $texto): array
{
    $limpo = trim($texto);
    if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/s', $limpo, $m)) {
        $limpo = $m[1];
    } elseif (preg_match('/(\{.*\})/s', $limpo, $m)) {
        $limpo = $m[1];
    }

    $dados = json_decode($limpo, true);
    $sugestoes = [];
    if (is_array($dados['sugestoes'] ?? null)) {
        foreach ($dados['sugestoes'] as $indice => $item) {
            if (!is_array($item)) {
                continue;
            }
            $corpo = trim((string) ($item['texto'] ?? ''));
            if ($corpo === '') {
                continue;
            }
            $titulo = trim(mb_substr((string) ($item['titulo'] ?? ('Opção ' . ($indice + 1))), 0, 40));
            $sugestoes[] = ['titulo' => $titulo !== '' ? $titulo : 'Opção ' . ($indice + 1), 'texto' => $corpo];
            if (count($sugestoes) >= 3) {
                break;
            }
        }
    }

    if ($sugestoes === [] && trim($texto) !== '') {
        $sugestoes[] = ['titulo' => 'Sugestão', 'texto' => trim(mb_substr($texto, 0, 1500))];
    }

    return $sugestoes;
}
