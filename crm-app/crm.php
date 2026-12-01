<?php
// CRM: caixa única de conversas do WhatsApp (API oficial), Messenger e Instagram.
// Nesta primeira fase, só o desenvolvedor acessa (exigirDesenvolvedor()).
// - Regras e banco: lib/Crm.php; reservas e clientes: lib/CrmReservas.php; automações: lib/CrmAutomacao.php;
//   envios em lote: lib/CrmEnvios.php; HTML da lista e das mensagens: lib/CrmTela.php; comportamento: crm.js.
// - As ações aceitam POST comum (volta para a conversa) e POST do crm.js com o cabeçalho X-CRM-Ajax: 1
//   (responde JSON e a tela se atualiza sem recarregar).
// - ?abrir_cliente=<id> e ?abrir_reserva=<id> (atalhos de Clientes, Reservas e Dashboard): abre a conversa
//   do telefone do cliente/reserva ou a "Nova conversa" já preenchida. O telefone nunca vai no endereço
//   (o endereço entra nos logs): o preenchimento da "Nova conversa" passa pela sessão.

require __DIR__ . '/auth.php';
require __DIR__ . '/conexao.php';
require_once __DIR__ . '/lib/Crm.php';
require_once __DIR__ . '/lib/CrmTela.php';
exigirDesenvolvedor();

garantirTabelaClientes($pdo);
garantirColunaChurrascariaClientes($pdo);
garantirColunaChurrascaria($pdo);
garantirTabelaTiposReserva($pdo);
garantirColunaTipoReserva($pdo);
garantirColunaMesasAlocadasReservas($pdo);
crmGarantirTabelas($pdo);

$autor = ['id' => (int) $_SESSION['funcionario_id'], 'nome' => (string) ($_SESSION['funcionario_nome'] ?? '')];
$ajax = ($_SERVER['HTTP_X_CRM_AJAX'] ?? '') === '1';

// ── Filtros da lista (vão em todos os links e voltam depois de cada ação) ──────
$abasCrm = [
    'todas' => 'Todas',
    'aguardando' => 'Aguardando',
    'nao_lidas' => 'Não lidas',
    'abertas' => 'Abertas',
    'minhas' => 'Minhas',
    'encerradas' => 'Encerradas',
];
$fonteFiltros = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
// Filtro de canal: "whatsapp" ou, com duas contas no canal, "whatsapp:2" (só a conta 2).
$valorCanal = (string) ($fonteFiltros['f_canal'] ?? $fonteFiltros['canal'] ?? '');
$canalFiltro = explode(':', $valorCanal, 2)[0];
$indiceFiltro = str_contains($valorCanal, ':') ? (int) explode(':', $valorCanal, 2)[1] : 0;
if (!array_key_exists($canalFiltro, CRM_CANAIS)) {
    $valorCanal = '';
} elseif ($indiceFiltro > 0 && !in_array($indiceFiltro, array_column(crmContasDoCanal($canalFiltro), 'indice'), true)) {
    $valorCanal = $canalFiltro;
}
$filtros = [
    'aba' => array_key_exists($fonteFiltros['f_aba'] ?? $fonteFiltros['aba'] ?? '', $abasCrm) ? ($fonteFiltros['f_aba'] ?? $fonteFiltros['aba']) : 'todas',
    'canal' => $valorCanal,
    'etiqueta' => (int) ($fonteFiltros['f_etiqueta'] ?? $fonteFiltros['etiqueta'] ?? 0),
    'busca' => mb_substr(trim((string) ($fonteFiltros['f_busca'] ?? $fonteFiltros['busca'] ?? '')), 0, 80),
];
if ($filtros['aba'] === 'todas') {
    $filtros['aba'] = '';
}

function crmCamposFiltro(array $filtros): string
{
    $html = '';
    foreach ($filtros as $chave => $valor) {
        $html .= '<input type="hidden" name="f_' . e($chave) . '" value="' . e((string) $valor) . '">';
    }

    return $html;
}

function crmAvisar(string $tipo, string $texto): void
{
    $_SESSION['crm_aviso'] = ['tipo' => $tipo, 'texto' => $texto];
}

/** Termina a ação: JSON para o crm.js; no POST comum, aviso na sessão e volta para a tela. */
function crmResponder(bool $ok, ?string $mensagem, string $url, bool $ajax, array $extra = []): void
{
    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(array_merge(['ok' => $ok, 'mensagem' => $mensagem], $extra), JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($mensagem !== null) {
        crmAvisar($ok ? 'ok' : 'erro', $mensagem);
    }
    header('Location: ' . $url);
    exit;
}

/** Telefone da conversa para achar reservas: o do cliente ligado ou, no WhatsApp, o do contato. */
function crmTelefoneDaConversa(array $conversa, ?array $cliente): string
{
    if ($cliente !== null && (string) $cliente['telefone'] !== '') {
        return (string) $cliente['telefone'];
    }

    return $conversa['canal'] === 'whatsapp' ? (string) $conversa['contato_externo'] : '';
}

/** A reserva, se for do mesmo telefone da conversa (ou do cliente ligado a ela). */
function crmReservaDaConversa(PDO $pdo, array $conversa, int $reservaId): ?array
{
    $reserva = historicoBuscarRegistro($pdo, 'reserva', $reservaId);
    if ($reserva === null) {
        return null;
    }

    $chaves = array_filter([
        $conversa['canal'] === 'whatsapp' ? crmChaveTelefone((string) $conversa['contato_externo']) : null,
        ($cliente = crmClienteDaConversa($pdo, $conversa)) !== null ? crmChaveTelefone((string) $cliente['telefone']) : null,
    ]);

    return in_array(crmChaveTelefone((string) $reserva['telefone']), $chaves, true) ? $reserva : null;
}

/** Abre a "Nova conversa" já preenchida (os dados vão pela sessão, não pelo endereço). */
function crmIrParaNovaConversa(string $telefone, string $nome, array $filtros = []): string
{
    $_SESSION['crm_nova_dados'] = ['telefone' => mb_substr($telefone, 0, 30), 'nome' => mb_substr($nome, 0, 200)];

    return crmUrl($filtros, ['nova' => 1]);
}

// ── ?abrir_cliente=<id> / ?abrir_reserva=<id>: vindo de Clientes, Reservas ou Dashboard ──
if (isset($_GET['abrir_cliente']) || isset($_GET['abrir_reserva'])) {
    $origem = isset($_GET['abrir_reserva'])
        ? historicoBuscarRegistro($pdo, 'reserva', (int) $_GET['abrir_reserva'])
        : crmBuscarCliente($pdo, (int) $_GET['abrir_cliente']);
    if ($origem === null) {
        crmAvisar('erro', 'Cliente ou reserva não encontrado.');
        header('Location: crm.php');
        exit;
    }
    $telefoneAbrir = (string) $origem['telefone'];
    $nomeAbrir = (string) ($origem['nome'] ?? $origem['nome_cliente'] ?? '');
    $existente = crmConversaPorTelefone($pdo, $telefoneAbrir);
    header('Location: ' . ($existente !== null ? crmUrl([], ['c' => (int) $existente['id']]) : crmIrParaNovaConversa($telefoneAbrir, $nomeAbrir)));
    exit;
}

// ── Busca de clientes para vincular e para a nova conversa (JSON) ───────────────
if (($_GET['acao'] ?? '') === 'buscar_clientes') {
    header('Content-Type: application/json; charset=utf-8');
    $termo = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60);
    if (mb_strlen($termo) < 2) {
        echo '[]';
        exit;
    }

    $like = '%' . addcslashes($termo, '%_\\') . '%';
    $digitos = crmSoDigitos($termo);
    $stmt = $pdo->prepare(
        'SELECT id, nome, telefone, churrascaria FROM clientes
         WHERE nome LIKE ? OR telefone LIKE ? OR (? <> \'\' AND ' . crmSqlDigitos('telefone') . ' LIKE ?)
         ORDER BY nome LIMIT 10'
    );
    $stmt->execute([$like, $like, $digitos, '%' . $digitos . '%']);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
    exit;
}

// Figurinhas já recebidas ou enviadas (painel de figurinhas do compositor).
if (($_GET['acao'] ?? '') === 'figurinhas') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(crmFigurinhasRecentes($pdo));
    exit;
}

/** Maior arquivo que o PHP deste servidor aceita num envio (upload_max_filesize e post_max_size). */
function crmLimiteUpload(): int
{
    $bytes = function (string $valor): int {
        $valor = trim($valor);
        $numero = (int) $valor;
        $unidade = strtolower(substr($valor, -1));

        return $numero * (['g' => 1073741824, 'm' => 1048576, 'k' => 1024][$unidade] ?? 1);
    };
    $limites = array_filter([$bytes((string) ini_get('upload_max_filesize')), $bytes((string) ini_get('post_max_size'))]);

    return $limites !== [] ? min($limites) : 2 * 1048576;
}

// ── Ações (POST) ────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Arquivo maior que o post_max_size: o PHP descarta o formulário inteiro (até o token).
    if ($_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        crmResponder(false, 'Arquivo grande demais para o servidor (máximo ' . crmMidiaTamanho(crmLimiteUpload()) . ').', 'crm.php', $ajax);
    }
    verificarCsrf();
    $acao = (string) ($_POST['acao'] ?? '');
    $conversaId = (int) ($_POST['conversa_id'] ?? 0);
    $conversa = $conversaId > 0 ? crmBuscarConversa($pdo, $conversaId) : null;

    if ($acao === 'nova_conversa') {
        $telefoneDigitado = (string) ($_POST['telefone'] ?? '');
        $digitos = crmTelefoneParaWhatsapp($telefoneDigitado);
        $template = crmBuscarTemplate($pdo, (int) ($_POST['template_id'] ?? 0));
        $nome = crmLimparTexto((string) ($_POST['nome'] ?? ''), 200);
        $voltarNova = $ajax ? crmUrl($filtros, ['nova' => 1]) : crmIrParaNovaConversa($telefoneDigitado, $nome, $filtros);

        if ($digitos === '') {
            crmResponder(false, 'Informe um telefone válido, com DDD.', $voltarNova, $ajax);
        }
        if ($template === null) {
            crmResponder(false, 'Escolha um modelo aprovado. O primeiro contato pelo WhatsApp só pode ser feito com modelo.', $voltarNova, $ajax);
        }

        // Com dois números de WhatsApp, a equipe escolhe por qual escrever (sem escolha, vale o número 1).
        $contaEscolhida = (string) ($_POST['conta'] ?? '');
        $contaNova = '';
        foreach (crmContasDoCanal('whatsapp') as $item) {
            if ($item['conta'] === $contaEscolhida) {
                $contaNova = $item['conta'];
            }
        }

        // Já existe conversa com este número (com ou sem o nono dígito) nesta conta? Usa a mesma.
        $existente = crmConversaPorTelefone($pdo, $digitos, $contaNova);
        $conversa = $existente ?? crmObterConversa($pdo, 'whatsapp', $digitos, $nome !== '' ? $nome : null, $contaNova);
        $resultado = crmEnviarTemplate($pdo, $conversa, $template, (array) ($_POST['variaveis'] ?? []), $autor);

        if (!$resultado['ok'] && $existente === null) {
            // Igual ao Projeto-X: se a Meta recusou, a conversa nova não fica gravada.
            $pdo->prepare('DELETE FROM crm_conversas WHERE id = ?')->execute([$conversa['id']]);
            crmResponder(false, $resultado['erro'], $voltarNova, $ajax);
        }

        crmResponder($resultado['ok'], $resultado['ok'] ? 'Modelo enviado.' : $resultado['erro'], crmUrl($filtros, ['c' => (int) $conversa['id']]), $ajax);
    }

    if ($conversa === null) {
        crmResponder(false, 'Conversa não encontrada.', crmUrl($filtros), $ajax);
    }

    $voltar = crmUrl($filtros, ['c' => (int) $conversa['id']] + (!empty($_POST['ficha']) ? ['ficha' => 1] : []));

    switch ($acao) {
        case 'enviar_texto':
            $texto = (string) ($_POST['texto'] ?? '');
            $resultado = crmEnviarTexto($pdo, $conversa, $texto, $autor, ['resposta_a' => (int) ($_POST['resposta_a'] ?? 0)]);
            if (!$resultado['ok'] && !$ajax) {
                $_SESSION['crm_rascunho'] = [(int) $conversa['id'], $texto];
            }
            crmResponder($resultado['ok'], $resultado['ok'] ? null : $resultado['erro'], $voltar, $ajax);
            // no break: crmResponder() termina a requisição

        case 'enviar_midia':
            $arquivo = $_FILES['arquivo'] ?? null;
            $erroUpload = is_array($arquivo) ? (int) $arquivo['error'] : UPLOAD_ERR_NO_FILE;
            if ($erroUpload === UPLOAD_ERR_INI_SIZE || $erroUpload === UPLOAD_ERR_FORM_SIZE) {
                crmResponder(false, 'Arquivo grande demais para o servidor (máximo ' . crmMidiaTamanho(crmLimiteUpload()) . ').', $voltar, $ajax);
            }
            if ($erroUpload !== UPLOAD_ERR_OK || !is_uploaded_file((string) $arquivo['tmp_name'])) {
                crmResponder(false, 'Escolha um arquivo para enviar.', $voltar, $ajax);
            }
            $tipoPedido = in_array($_POST['tipo'] ?? '', ['sticker', 'voz'], true) ? $_POST['tipo'] : 'auto';
            $resultado = crmEnviarMidia($pdo, $conversa, (string) file_get_contents((string) $arquivo['tmp_name']),
                (string) $arquivo['name'], $tipoPedido, (string) ($_POST['texto'] ?? ''), $autor, (int) ($_POST['resposta_a'] ?? 0));
            crmResponder($resultado['ok'], $resultado['erro'], $voltar, $ajax);
            // no break: crmResponder() termina a requisição

        case 'enviar_figurinha':
            // Reenvia uma figurinha que já está no CRM (recebida ou enviada antes).
            $stmt = $pdo->prepare("SELECT m.*, c.conta AS conversa_conta FROM crm_mensagens m JOIN crm_conversas c ON c.id = m.conversa_id WHERE m.id = ? AND m.tipo = 'midia' AND m.midia_tipo = 'sticker'");
            $stmt->execute([(int) ($_POST['figurinha_id'] ?? 0)]);
            $origem = $stmt->fetch(PDO::FETCH_ASSOC);
            $conteudo = $origem ? crmMidiaConteudo($origem) : null;
            if ($conteudo === null) {
                crmResponder(false, 'Não foi possível abrir esta figurinha (expirou na Meta ou o CRM está em modo de teste).', $voltar, $ajax);
            }
            $resultado = crmEnviarMidia($pdo, $conversa, $conteudo, 'figurinha.webp', 'sticker', '', $autor);
            crmResponder($resultado['ok'], $resultado['erro'], $voltar, $ajax);
            // no break: crmResponder() termina a requisição

        case 'reagir':
            // Reação com emoji a uma mensagem (emoji vazio tira a reação da equipe).
            $resultado = crmEnviarReacao($pdo, $conversa, (int) ($_POST['mensagem_id'] ?? 0), (string) ($_POST['emoji'] ?? ''), $autor);
            crmResponder($resultado['ok'], $resultado['ok'] ? null : $resultado['erro'], $voltar, $ajax, ['emoji' => $resultado['emoji']]);
            // no break: crmResponder() termina a requisição

        case 'enviar_template':
            $template = crmBuscarTemplate($pdo, (int) ($_POST['template_id'] ?? 0));
            if ($template === null) {
                crmResponder(false, 'Escolha um modelo.', $voltar, $ajax);
            }
            // O modelo de lembrete leva a próxima reserva: o "Confirmar" do cliente confirma a reserva certa.
            $opcoesTemplate = [];
            if ((int) $template['id'] === (int) crmAjuste($pdo, 'modelo_lembrete')) {
                $proxima = crmResumoReservas(crmReservasDoTelefone($pdo, crmTelefoneDaConversa($conversa, crmClienteDaConversa($pdo, $conversa))))['proximas'][0] ?? null;
                $opcoesTemplate['reserva_id'] = $proxima !== null ? (int) $proxima['id'] : null;
            }
            $resultado = crmEnviarTemplate($pdo, $conversa, $template, (array) ($_POST['variaveis'] ?? []), $autor, $opcoesTemplate);
            crmResponder($resultado['ok'], $resultado['ok'] ? 'Modelo enviado.' : $resultado['erro'], $voltar, $ajax);

        case 'nota':
            $texto = crmLimparTexto((string) ($_POST['texto'] ?? ''), 2000);
            if ($texto === '') {
                crmResponder(false, 'Escreva a nota.', $voltar, $ajax);
            }
            crmInserirMensagem($pdo, $conversa, ['direcao' => 'interna', 'tipo' => 'nota', 'corpo' => $texto, 'autor_id' => $autor['id'], 'autor_nome' => $autor['nome']]);
            crmResponder(true, 'Nota adicionada.', $voltar, $ajax);

        case 'assumir':
            $pdo->prepare('UPDATE crm_conversas SET responsavel_id = ?, responsavel_nome = ? WHERE id = ?')
                ->execute([$autor['id'], $autor['nome'], $conversa['id']]);
            crmMensagemSistema($pdo, $conversa, $autor['nome'] . ' assumiu a conversa.');
            crmRegistrarAtividade($pdo, (int) $conversa['id'], 'assumiu', $autor);
            crmResponder(true, null, $voltar, $ajax);

        case 'transferir':
            // Passa a conversa para outra pessoa da equipe (ou devolve para a fila, sem responsável).
            $paraId = (int) ($_POST['para_id'] ?? 0);
            $recado = crmLimparTexto((string) ($_POST['recado'] ?? ''), 500);
            $atualId = (int) ($conversa['responsavel_id'] ?? 0);
            if ($paraId === $atualId) {
                crmResponder(false, $paraId === 0 ? 'A conversa já está sem responsável.' : 'A conversa já está com essa pessoa.', $voltar, $ajax);
            }
            $destino = null;
            if ($paraId !== 0) {
                $destino = crmEquipe($pdo)[$paraId] ?? null;
                if ($destino === null) {
                    crmResponder(false, 'Escolha uma pessoa ativa da equipe.', $voltar, $ajax);
                }
            }
            $pdo->prepare('UPDATE crm_conversas SET responsavel_id = ?, responsavel_nome = ? WHERE id = ?')
                ->execute([$destino['id'] ?? null, $destino['nome'] ?? null, $conversa['id']]);
            $paraSiMesmo = $destino !== null && $destino['id'] === $autor['id'];
            crmMensagemSistema($pdo, $conversa, $destino === null
                ? $autor['nome'] . ' devolveu a conversa para a fila (sem responsável).'
                : ($paraSiMesmo ? $autor['nome'] . ' assumiu a conversa.' : $autor['nome'] . ' transferiu a conversa para ' . $destino['nome'] . '.'));
            if ($recado !== '') {
                crmInserirMensagem($pdo, $conversa, ['direcao' => 'interna', 'tipo' => 'nota', 'corpo' => ($destino !== null && !$paraSiMesmo ? 'Para ' . $destino['nome'] . ': ' : '') . $recado,
                    'autor_id' => $autor['id'], 'autor_nome' => $autor['nome']]);
            }
            crmRegistrarAtividade($pdo, (int) $conversa['id'], $paraSiMesmo ? 'assumiu' : 'transferiu', $autor);
            Logger::audit('crm_conversa_transferida', ['conversa_id' => (int) $conversa['id'], 'de' => $atualId ?: null, 'para' => $destino['id'] ?? null]);

            $mensagemOk = $destino === null ? 'Conversa devolvida para a fila.' : ($paraSiMesmo ? 'A conversa agora é sua.' : 'Conversa transferida para ' . $destino['nome'] . '.');
            if ($destino !== null && !$paraSiMesmo) {
                // Aviso no celular/computador de quem recebeu (se ligou o sino do CRM).
                $clienteTransferido = crmClienteDaConversa($pdo, $conversa);
                $avisados = crmPushEnviar($pdo, crmPushInscricoes($pdo, $destino['id']), [
                    'titulo' => $autor['nome'] . ' passou uma conversa para você',
                    'corpo' => crmNomeConversa(['cliente_nome' => $clienteTransferido['nome'] ?? ''] + $conversa) . ($recado !== '' ? ': ' . $recado : ''),
                    'url' => 'crm.php?c=' . (int) $conversa['id'],
                    'tag' => 'crm-' . (int) $conversa['id'],
                    'tipo' => 'transferencia',
                ]);
                if (!$destino['acesso']) {
                    $mensagemOk .= ' Atenção: ' . $destino['nome'] . ' ainda não tem acesso ao CRM.';
                } elseif ($avisados['enviados'] > 0) {
                    $mensagemOk .= ' A pessoa recebeu um aviso no celular/computador.';
                }
            }
            crmResponder(true, $mensagemOk, crmUrl($filtros, ['c' => (int) $conversa['id']]), $ajax);

        case 'encerrar':
            $pdo->prepare("UPDATE crm_conversas SET estado = 'encerrada', nao_lidas = 0 WHERE id = ?")->execute([$conversa['id']]);
            crmMensagemSistema($pdo, $conversa, $autor['nome'] . ' encerrou a conversa.');
            crmRegistrarAtividade($pdo, (int) $conversa['id'], 'encerrou', $autor);
            crmResponder(true, null, $voltar, $ajax);

        case 'reabrir':
            $pdo->prepare("UPDATE crm_conversas SET estado = 'aberta' WHERE id = ?")->execute([$conversa['id']]);
            crmMensagemSistema($pdo, $conversa, $autor['nome'] . ' reabriu a conversa.');
            crmRegistrarAtividade($pdo, (int) $conversa['id'], 'reabriu', $autor);
            crmResponder(true, null, $voltar, $ajax);

        case 'nao_lida':
            $pdo->prepare('UPDATE crm_conversas SET nao_lidas = GREATEST(nao_lidas, 1) WHERE id = ?')->execute([$conversa['id']]);
            crmResponder(true, null, crmUrl($filtros), $ajax);

        case 'reativar_envios':
            $pdo->prepare('UPDATE crm_conversas SET descadastrado = 0, descadastrado_em = NULL WHERE id = ?')->execute([$conversa['id']]);
            crmMensagemSistema($pdo, $conversa, $autor['nome'] . ' reativou os envios (o contato voltou a pedir contato).');
            Logger::audit('crm_envios_reativados', ['conversa_id' => (int) $conversa['id']]);
            crmResponder(true, 'Envios reativados.', $voltar, $ajax);

        case 'renomear':
            $nome = crmLimparTexto((string) ($_POST['nome'] ?? ''), 200);
            $pdo->prepare('UPDATE crm_conversas SET nome_contato = ? WHERE id = ?')->execute([$nome, $conversa['id']]);
            crmResponder(true, 'Nome do contato salvo.', $voltar, $ajax);

        case 'vincular_cliente':
            $cliente = crmBuscarCliente($pdo, (int) ($_POST['cliente_id'] ?? 0));
            if ($cliente === null) {
                crmResponder(false, 'Cliente não encontrado.', $voltar, $ajax);
            }
            $pdo->prepare('UPDATE crm_conversas SET cliente_id = ? WHERE id = ?')->execute([$cliente['id'], $conversa['id']]);
            crmMensagemSistema($pdo, $conversa, $autor['nome'] . ' vinculou a conversa ao cliente ' . $cliente['nome'] . '.');
            crmResponder(true, 'Conversa vinculada a ' . $cliente['nome'] . '.', $voltar, $ajax);

        case 'desvincular_cliente':
            $pdo->prepare('UPDATE crm_conversas SET cliente_id = NULL WHERE id = ?')->execute([$conversa['id']]);
            crmMensagemSistema($pdo, $conversa, $autor['nome'] . ' desfez o vínculo com o cliente.');
            crmResponder(true, 'Vínculo desfeito.', $voltar, $ajax);

        case 'cadastrar_cliente':
            $nome = crmLimparTexto((string) ($_POST['nome'] ?? ''), 100);
            $telefone = crmLimparTexto((string) ($_POST['telefone'] ?? ''), 20);
            $churrascariaCliente = (string) ($_POST['churrascaria'] ?? CHURRASCARIA_PADRAO);
            $nascimento = (string) ($_POST['data_nascimento'] ?? '');
            $nascimento = preg_match('/^\d{4}-\d{2}-\d{2}$/', $nascimento) ? $nascimento : null;

            if ($nome === '' || crmChaveTelefone($telefone) === null || !churrascariaReservaValida($churrascariaCliente)) {
                crmResponder(false, 'Informe nome, telefone com DDD e churrascaria do cliente.', $voltar, $ajax);
            }

            $existente = crmBuscarClientePorTelefone($pdo, $telefone);
            if ($existente !== null) {
                $clienteId = (int) $existente['id'];
                $mensagem = 'Já existia um cliente com esse telefone: a conversa foi vinculada a ele.';
            } else {
                $pdo->prepare('INSERT INTO clientes (nome, telefone, churrascaria, data_nascimento) VALUES (?, ?, ?, ?)')
                    ->execute([$nome, $telefone, $churrascariaCliente, $nascimento]);
                $clienteId = (int) $pdo->lastInsertId();
                $clienteCriado = historicoBuscarRegistro($pdo, 'cliente', $clienteId);
                registrarHistorico($pdo, 'cliente', $clienteId, 'criou', historicoDescrever('cliente', $clienteCriado) . ' (pelo CRM)', null, $clienteCriado);
                Logger::audit('cliente_criado', ['cliente_id' => $clienteId, 'origem' => 'crm']);
                $mensagem = 'Cliente cadastrado e vinculado à conversa.';
            }
            $pdo->prepare('UPDATE crm_conversas SET cliente_id = ? WHERE id = ?')->execute([$clienteId, $conversa['id']]);
            crmResponder(true, $mensagem, $voltar, $ajax);

        case 'etiquetas':
            // Formulário completo (sem JavaScript). Com JavaScript, cada etiqueta liga e desliga sozinha.
            $escolhidas = array_map('intval', (array) ($_POST['etiquetas'] ?? []));
            $pdo->prepare('DELETE FROM crm_conversa_etiquetas WHERE conversa_id = ?')->execute([$conversa['id']]);
            $inserir = $pdo->prepare('INSERT IGNORE INTO crm_conversa_etiquetas (conversa_id, etiqueta_id) SELECT ?, id FROM crm_etiquetas WHERE id = ?');
            foreach ($escolhidas as $etiquetaId) {
                $inserir->execute([$conversa['id'], $etiquetaId]);
            }
            crmResponder(true, 'Etiquetas salvas.', $voltar, $ajax);

        case 'etiqueta_alternar':
            $etiquetaId = (int) ($_POST['etiqueta_id'] ?? 0);
            $remover = $pdo->prepare('DELETE FROM crm_conversa_etiquetas WHERE conversa_id = ? AND etiqueta_id = ?');
            $remover->execute([$conversa['id'], $etiquetaId]);
            $marcada = false;
            if ($remover->rowCount() === 0) {
                $inserir = $pdo->prepare('INSERT IGNORE INTO crm_conversa_etiquetas (conversa_id, etiqueta_id) SELECT ?, id FROM crm_etiquetas WHERE id = ?');
                $inserir->execute([$conversa['id'], $etiquetaId]);
                $marcada = $inserir->rowCount() > 0;
            }
            crmResponder(true, null, $voltar, $ajax, ['marcada' => $marcada]);

        case 'criar_reserva':
            $dadosReserva = [
                'nome' => (string) ($_POST['nome'] ?? ''),
                'telefone' => (string) ($_POST['telefone'] ?? ''),
                'churrascaria' => (string) ($_POST['churrascaria'] ?? ''),
                'tipo_reserva' => (string) ($_POST['tipo_reserva'] ?? ''),
                'data' => (string) ($_POST['data'] ?? ''),
                'hora' => (string) ($_POST['hora'] ?? ''),
                'pessoas' => (string) ($_POST['pessoas'] ?? ''),
                'valor' => (string) ($_POST['valor'] ?? ''),
                'confirmacao' => (string) ($_POST['confirmacao'] ?? 'Pendente'),
                'observacao' => (string) ($_POST['observacao'] ?? ''),
                'data_nascimento' => (string) ($_POST['data_nascimento'] ?? ''),
                'forcar' => !empty($_POST['forcar']),
                'avisar' => !empty($_POST['avisar']),
            ];
            $resultado = crmCriarReserva($pdo, $dadosReserva, $autor);
            if (!$resultado['ok']) {
                $_SESSION['crm_form_reserva'] = ['conversa' => (int) $conversa['id'], 'dados' => $dadosReserva, 'duplicada' => $resultado['duplicada']];
                crmResponder(false, $resultado['erro'], crmUrl($filtros, ['c' => (int) $conversa['id'], 'ficha' => 1]) . '#nova-reserva-crm', $ajax);
            }

            $reserva = $resultado['reserva'];
            $cliente = crmBuscarClientePorTelefone($pdo, (string) $reserva['telefone']);
            if ($cliente !== null && (int) ($conversa['cliente_id'] ?? 0) !== (int) $cliente['id']) {
                $pdo->prepare('UPDATE crm_conversas SET cliente_id = ? WHERE id = ?')->execute([$cliente['id'], $conversa['id']]);
            }
            crmMensagemSistema($pdo, $conversa, $autor['nome'] . ' criou a reserva: ' . crmTextoReserva($reserva) . '.');
            crmVendaDaReserva($pdo, $conversa, $reserva, $autor); // conta como venda nos relatórios (sai se a reserva for cancelada)
            $mensagem = 'Reserva criada: ' . crmTextoReserva($reserva) . '.';

            if ($dadosReserva['avisar']) {
                $conversa = crmBuscarConversa($pdo, (int) $conversa['id']);
                $contexto = crmContexto($conversa, $cliente, $reserva, $autor);
                $estadoJanela = crmJanela($conversa)['estado'];
                $templateConfirmacao = crmTemplateFinalidade($pdo, 'confirmacao');
                if (!empty($conversa['descadastrado'])) {
                    $mensagem .= ' O cliente não foi avisado: ele pediu para não receber mensagens.';
                } elseif ($estadoJanela !== 'fechada') {
                    $envio = crmEnviarTexto($pdo, $conversa, crmPreencherTexto(crmAjuste($pdo, 'texto_reserva_criada'), $contexto), $autor, ['reserva_id' => (int) $reserva['id']]);
                    $mensagem .= $envio['ok'] ? ' O cliente recebeu a confirmação.' : ' Não deu para avisar o cliente: ' . $envio['erro'];
                } elseif ($conversa['canal'] === 'whatsapp' && $templateConfirmacao !== null) {
                    $envio = crmEnviarTemplate($pdo, $conversa, $templateConfirmacao, crmVariaveisPara(crmMapaVariaveis($templateConfirmacao), $contexto), $autor, ['reserva_id' => (int) $reserva['id']]);
                    $mensagem .= $envio['ok'] ? ' O cliente recebeu o modelo de confirmação.' : ' Não deu para avisar o cliente: ' . $envio['erro'];
                } else {
                    $mensagem .= ' O cliente não foi avisado: passou o prazo de resposta e não há modelo de confirmação escolhido.';
                }
            }
            crmResponder(true, $mensagem, $voltar, $ajax);

        case 'registrar_venda':
            // Resultado da conversa para os relatórios: venda fechada ou perdida (com o motivo).
            $resultadoVenda = crmRegistrarVenda($pdo, $conversa, [
                'resultado' => (string) ($_POST['resultado'] ?? ''),
                'tipo' => (string) ($_POST['tipo'] ?? ''),
                'descricao' => (string) ($_POST['descricao'] ?? ''),
                'valor' => (string) ($_POST['valor'] ?? ''),
                'pessoas' => (string) ($_POST['pessoas'] ?? ''),
                'motivo' => (string) ($_POST['motivo'] ?? ''),
                'churrascaria' => (string) ($_POST['churrascaria'] ?? ''),
            ], $autor);
            if ($resultadoVenda['ok']) {
                $perdida = ($_POST['resultado'] ?? '') === 'perdida';
                crmMensagemSistema($pdo, $conversa, $autor['nome'] . ($perdida
                    ? ' marcou a venda como perdida (' . (CRM_MOTIVOS_PERDA[$_POST['motivo'] ?? ''] ?? 'outro motivo') . ').'
                    : ' registrou uma venda: ' . (CRM_TIPOS_VENDA[$_POST['tipo'] ?? ''] ?? 'Outra venda') . '.'));
            }
            crmResponder($resultadoVenda['ok'], $resultadoVenda['ok'] ? (($_POST['resultado'] ?? '') === 'perdida' ? 'Perda registrada.' : 'Venda registrada.') : $resultadoVenda['erro'],
                $voltar . '#crm-resultado', $ajax);

        case 'excluir_venda':
            $stmt = $pdo->prepare('DELETE FROM crm_vendas WHERE id = ? AND conversa_id = ?');
            $stmt->execute([(int) ($_POST['venda_id'] ?? 0), $conversa['id']]);
            if ($stmt->rowCount() > 0) {
                crmMensagemSistema($pdo, $conversa, $autor['nome'] . ' apagou um resultado de venda.');
            }
            crmResponder($stmt->rowCount() > 0, $stmt->rowCount() > 0 ? 'Resultado apagado.' : 'Resultado não encontrado.', $voltar . '#crm-resultado', $ajax);

        case 'reserva_confirmar':
        case 'reserva_cancelar':
            $reserva = crmReservaDaConversa($pdo, $conversa, (int) ($_POST['reserva_id'] ?? 0));
            if ($reserva === null) {
                crmResponder(false, 'Reserva não encontrada para este contato.', $voltar, $ajax);
            }
            $resultado = crmAlterarReserva($pdo, (int) $reserva['id'], $acao === 'reserva_confirmar' ? 'confirmar' : 'cancelar', $autor, 'pelo CRM');
            if ($resultado['ok'] && $resultado['mudou']) {
                crmMensagemSistema($pdo, $conversa, $autor['nome'] . ($acao === 'reserva_confirmar' ? ' confirmou' : ' cancelou') . ' a reserva de '
                    . crmDataCurta((string) $reserva['data_reserva']) . ' às ' . crmHoraFalada((string) $reserva['hora_reserva']) . '.');
            }
            crmResponder($resultado['ok'], $resultado['ok'] ? ($acao === 'reserva_confirmar' ? 'Reserva confirmada.' : 'Reserva cancelada.') : $resultado['erro'], $voltar, $ajax);

        case 'enviar_finalidade':
            // Lembrete de uma reserva ou parabéns, pelo mesmo caminho dos envios em lote (fica registrado e não repete).
            $finalidade = ($_POST['finalidade'] ?? '') === 'aniversario' ? 'aniversario' : 'lembrete';
            $template = crmTemplateFinalidade($pdo, $finalidade);
            if ($conversa['canal'] !== 'whatsapp') {
                crmResponder(false, 'Lembrete e parabéns saem só pelo WhatsApp.', $voltar, $ajax);
            }
            if ($template === null) {
                crmResponder(false, 'Escolha o modelo ' . ($finalidade === 'lembrete' ? 'de lembrete' : 'de aniversário') . ' em Ajustes do CRM > Automações.', $voltar, $ajax);
            }

            if ($finalidade === 'lembrete') {
                $reserva = crmReservaDaConversa($pdo, $conversa, (int) ($_POST['reserva_id'] ?? 0));
                if ($reserva === null) {
                    crmResponder(false, 'Reserva não encontrada para este contato.', $voltar, $ajax);
                }
                $destinos = array_values(array_filter(
                    crmDestinosLembrete($pdo, (string) $reserva['data_reserva'], null, false),
                    fn ($destino) => $destino['id'] === (int) $reserva['id']
                ));
                $descricao = 'Lembrete pela conversa: ' . $reserva['nome_cliente'] . ' · ' . crmDataCurta((string) $reserva['data_reserva']);
            } else {
                $cliente = crmClienteDaConversa($pdo, $conversa);
                if ($cliente === null || empty($cliente['data_nascimento'])) {
                    crmResponder(false, 'Ligue a conversa a um cliente com data de nascimento.', $voltar, $ajax);
                }
                $chave = crmChaveParabens($cliente);
                $proxima =crmResumoReservas(crmReservasDoTelefone($pdo, (string) $cliente['telefone']))['proximas'][0] ?? null;
                $destinos = [crmMontarDestino([
                    'id' => (int) $cliente['id'],
                    'chave' => $chave,
                    'cliente_id' => (int) $cliente['id'],
                    'reserva_id' => null,
                    'nome' => (string) $cliente['nome'],
                    'contexto' => crmContexto($conversa, $cliente, $proxima, $autor),
                ], (string) $cliente['telefone'], crmChavesDescadastradas($pdo), crmConversasPorChave($pdo), crmEnviosPorChave($pdo, [$chave]))];
                $descricao = 'Parabéns pela conversa: ' . $cliente['nome'];
            }

            $lote = crmCriarLote($pdo, $finalidade, $descricao, $template, $destinos, $autor);
            if (!$lote['ok']) {
                crmResponder(false, $lote['erro'], $voltar, $ajax);
            }
            crmProcessarEnvios($pdo, (int) $lote['lote_id'], 5, 20.0);
            $resumoLote = crmResumoLote($pdo, (int) $lote['lote_id']);
            $enviou = $resumoLote['enviado'] > 0;
            $erroEnvio = null;
            if (!$enviou) {
                $stmt = $pdo->prepare('SELECT erro FROM crm_envios WHERE lote_id = ? ORDER BY id DESC LIMIT 1');
                $stmt->execute([(int) $lote['lote_id']]);
                $erroEnvio = (string) ($stmt->fetchColumn() ?: 'O envio ficou na fila.');
            }
            crmResponder($enviou, $enviou ? ($finalidade === 'lembrete' ? 'Lembrete enviado.' : 'Parabéns enviado.') : $erroEnvio, $voltar, $ajax);

        case 'simular_botao':
            // Só no modo de teste: faz de conta que o cliente tocou num botão do modelo ou do menu (passa pelo mesmo caminho do webhook).
            if (($conversa['canal'] === 'whatsapp' && crmWhatsappConfigurado()) || ($conversa['canal'] !== 'whatsapp' && crmPaginaConfigurada())) {
                crmResponder(false, 'A simulação de botão só existe no modo de teste.', $voltar, $ajax);
            }
            $stmt = $pdo->prepare("SELECT * FROM crm_mensagens WHERE id = ? AND conversa_id = ? AND tipo IN ('template', 'menu') AND status = 'simulada'");
            $stmt->execute([(int) ($_POST['mensagem_id'] ?? 0), $conversa['id']]);
            $mensagemSimulada = $stmt->fetch(PDO::FETCH_ASSOC);
            $indice = (int) ($_POST['indice'] ?? -1);
            $botao = $mensagemSimulada ? (crmBotoesTemplate($mensagemSimulada)[$indice] ?? null) : null;
            if ($botao === null || ($botao['tipo'] ?? '') !== 'QUICK_REPLY') {
                crmResponder(false, 'Botão não encontrado.', $voltar, $ajax);
            }
            $payloadBotao = (string) ($botao['id'] ?? '');
            if ($payloadBotao === '') {
                $payloadBotao = !empty($mensagemSimulada['reserva_id']) ? 'crm:reserva:' . (int) $mensagemSimulada['reserva_id'] . ':' . $indice : (string) $botao['texto'];
            }
            $idSimulado = 'simulado.' . bin2hex(random_bytes(10));
            if ($conversa['canal'] === 'whatsapp') {
                $ehMenu = $mensagemSimulada['tipo'] === 'menu';
                $msgSimulada = $ehMenu
                    ? [
                        'id' => $idSimulado,
                        'from' => $conversa['contato_externo'],
                        'timestamp' => (string) time(),
                        'type' => 'interactive',
                        'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $payloadBotao, 'title' => (string) $botao['texto']]],
                    ]
                    : [
                        'id' => $idSimulado,
                        'from' => $conversa['contato_externo'],
                        'timestamp' => (string) time(),
                        'type' => 'button',
                        'button' => ['text' => (string) $botao['texto'], 'payload' => $payloadBotao],
                    ];
                crmProcessarPayload($pdo, ['object' => 'whatsapp_business_account', 'entry' => [['id' => '0', 'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['phone_number_id' => crmIdRecebimento('whatsapp', (string) $conversa['conta'])],
                        'contacts' => [['wa_id' => $conversa['contato_externo'], 'profile' => ['name' => $conversa['nome_contato']]]],
                        'messages' => [$msgSimulada],
                    ],
                ]]]]]);
            } else {
                $entradaId = crmIdRecebimento((string) $conversa['canal'], (string) $conversa['conta']);
                crmProcessarPayload($pdo, ['object' => $conversa['canal'] === 'messenger' ? 'page' : 'instagram', 'entry' => [['id' => $entradaId, 'time' => time() * 1000, 'messaging' => [[
                    'sender' => ['id' => $conversa['contato_externo']],
                    'recipient' => ['id' => $entradaId],
                    'timestamp' => time() * 1000,
                    'message' => ['mid' => $idSimulado, 'text' => (string) $botao['texto'], 'quick_reply' => ['payload' => $payloadBotao]],
                ]]]]]);
            }
            crmResponder(true, 'Toque simulado em "' . $botao['texto'] . '".', $voltar, $ajax, ['recarregar' => true]);

        case 'enviar_menu':
            // Envia o menu padrão ("Fazer reserva / Ver cardápio / Endereço / Falar com atendente") ou opções avulsas.
            if (($_POST['modo_menu'] ?? 'padrao') === 'custom') {
                $linhasOpcoes = preg_split('/\r?\n/', (string) ($_POST['opcoes_texto'] ?? '')) ?: [];
                $opcoesCustom = [];
                foreach ($linhasOpcoes as $linhaOp) {
                    $linhaOp = trim($linhaOp);
                    if ($linhaOp !== '') {
                        $opcoesCustom[] = ['titulo' => $linhaOp];
                    }
                }
                $resultado = crmEnviarInterativo($pdo, $conversa, (string) ($_POST['texto_menu'] ?? ''), $opcoesCustom, $autor, [
                    'titulo_lista' => (string) ($_POST['titulo_lista'] ?? 'Ver opções'),
                ]);
            } else {
                $resultado = crmEnviarMenuPadrao($pdo, $conversa, $autor, false);
            }
            crmResponder($resultado['ok'], $resultado['ok'] ? 'Menu com botões enviado.' : $resultado['erro'], $voltar, $ajax);

        case 'agendar_mensagem':
            $resultado = crmAgendarMensagem($pdo, $conversa, [
                'texto' => (string) ($_POST['texto'] ?? ''),
                'template_id' => (int) ($_POST['template_id'] ?? 0),
                'variaveis' => (array) ($_POST['variaveis'] ?? []),
                'enviar_em' => (string) ($_POST['enviar_em'] ?? ''),
                'cancelar_se_responder' => !empty($_POST['cancelar_se_responder']),
            ], $autor);
            $msgOk = 'Mensagem agendada.' . (!empty($resultado['aviso_janela']) ? ' ' . $resultado['aviso_janela'] : '');
            crmResponder($resultado['ok'], $resultado['ok'] ? $msgOk : $resultado['erro'], $voltar, $ajax, ['recarregar' => $resultado['ok']]);

        case 'cancelar_agendada':
            $ok = crmCancelarAgendada($pdo, (int) ($_POST['agendada_id'] ?? 0), (int) $conversa['id'], $autor);
            crmResponder($ok, $ok ? 'Agendamento cancelado.' : 'Agendamento não encontrado ou já enviado.', $voltar, $ajax, ['recarregar' => $ok]);

        case 'sugerir_ia':
            $clienteIa = crmClienteDaConversa($pdo, $conversa);
            $telIa = crmTelefoneDaConversa($conversa, $clienteIa);
            $resumoIa = crmResumoReservas($telIa !== '' ? crmReservasDoTelefone($pdo, $telIa) : []);
            $oportunidadesIa = crmFunilDaConversa($pdo, $conversa, $telIa);
            $resultado = crmIaSugerir($pdo, $conversa, $clienteIa, $resumoIa, $oportunidadesIa, $autor, (string) ($_POST['instrucao'] ?? ''));
            crmResponder($resultado['ok'], $resultado['ok'] ? null : $resultado['erro'], $voltar, $ajax, ['sugestoes' => $resultado['sugestoes']]);

        case 'funil_criar':
            $resultado = crmFunilSalvar($pdo, [
                'conversa_id' => (int) $conversa['id'],
                'nome' => (string) ($_POST['nome'] ?? ''),
                'telefone' => (string) ($_POST['telefone'] ?? ''),
                'churrascaria' => (string) ($_POST['churrascaria'] ?? ''),
                'tipo' => (string) ($_POST['tipo_evento'] ?? 'outro'),
                'etapa' => (string) ($_POST['etapa'] ?? 'novo'),
                'valor' => (string) ($_POST['valor'] ?? '0'),
                'data_evento' => (string) ($_POST['data_evento'] ?? ''),
                'pessoas' => (string) ($_POST['pessoas'] ?? '0'),
                'retorno_em' => (string) ($_POST['retorno_em'] ?? ''),
                'retorno_nota' => (string) ($_POST['retorno_nota'] ?? ''),
                'observacao' => (string) ($_POST['observacao'] ?? ''),
            ], $autor);
            crmResponder($resultado['ok'], $resultado['ok'] ? 'Orçamento criado no funil.' : $resultado['erro'], $voltar . '#crm-funil-ficha', $ajax);

        case 'funil_mover':
            $resultado = crmFunilMover($pdo, (int) ($_POST['oportunidade_id'] ?? 0), (string) ($_POST['etapa'] ?? ''), $autor, (string) ($_POST['motivo_perda'] ?? ''));
            crmResponder($resultado['ok'], $resultado['ok'] ? 'Etapa do funil atualizada.' : $resultado['erro'], $voltar . '#crm-funil-ficha', $ajax);

        case 'funil_retorno_feito':
            $ok = crmFunilRemarcarRetorno($pdo, (int) ($_POST['oportunidade_id'] ?? 0), null, $autor);
            crmResponder($ok, $ok ? 'Retorno marcado como feito.' : 'Orçamento não encontrado.', $voltar . '#crm-funil-ficha', $ajax);
    }

    crmResponder(false, 'Ação desconhecida.', $voltar, $ajax);
}

// ── Dados da tela ───────────────────────────────────────────────────────────────
$conversaAtualId = (int) ($_GET['c'] ?? 0);
$parcial = ($_GET['parcial'] ?? '') === '1';

// Conversa antiga cujo cliente foi cadastrado depois (ex.: numa reserva): liga sozinha, no máximo a cada 2 minutos.
if (!$parcial && time() - (int) ($_SESSION['crm_vinculo_em'] ?? 0) > 120) {
    crmVincularPendentes($pdo);
    $_SESSION['crm_vinculo_em'] = time();
}

const CRM_SQL_AGUARDANDO = "c.estado = 'aberta' AND c.descadastrado = 0 AND c.ultima_msg_cliente_em IS NOT NULL
    AND (c.ultima_msg_equipe_em IS NULL OR c.ultima_msg_equipe_em < c.ultima_msg_cliente_em)";

function crmCarregarLista(PDO $pdo, array $filtros, int $funcionarioId): array
{
    $where = ['1 = 1'];
    $parametros = [];
    $ordem = 'c.ultima_msg_em DESC, c.id DESC';

    if ($filtros['aba'] === 'nao_lidas') {
        $where[] = 'c.nao_lidas > 0';
    } elseif ($filtros['aba'] === 'aguardando') {
        $where[] = '(' . CRM_SQL_AGUARDANDO . ')';
        $ordem = 'c.ultima_msg_cliente_em ASC'; // quem espera há mais tempo primeiro
    } elseif ($filtros['aba'] === 'abertas') {
        $where[] = "c.estado = 'aberta'";
    } elseif ($filtros['aba'] === 'encerradas') {
        $where[] = "c.estado = 'encerrada'";
    } elseif ($filtros['aba'] === 'minhas') {
        $where[] = 'c.responsavel_id = ?';
        $parametros[] = $funcionarioId;
    }

    if ($filtros['canal'] !== '') {
        [$canalFiltro, $indiceFiltro] = array_pad(explode(':', $filtros['canal'], 2), 2, '');
        $where[] = 'c.canal = ?';
        $parametros[] = $canalFiltro;
        if ($indiceFiltro !== '') {
            foreach (crmContasDoCanal($canalFiltro) as $item) {
                if ($item['indice'] === (int) $indiceFiltro) {
                    $where[] = 'c.conta = ?';
                    $parametros[] = $item['conta'];
                }
            }
        }
    }

    if ($filtros['etiqueta'] > 0) {
        $where[] = 'EXISTS (SELECT 1 FROM crm_conversa_etiquetas ce WHERE ce.conversa_id = c.id AND ce.etiqueta_id = ?)';
        $parametros[] = $filtros['etiqueta'];
    }

    if ($filtros['busca'] !== '') {
        $like = '%' . addcslashes($filtros['busca'], '%_\\') . '%';
        $digitos = crmSoDigitos($filtros['busca']);
        $where[] = "(c.nome_contato LIKE ? OR c.telefone LIKE ? OR c.usuario_social LIKE ? OR cl.nome LIKE ?
            OR (? <> '' AND (c.contato_externo LIKE ? OR " . crmSqlDigitos('cl.telefone') . " LIKE ?))
            OR EXISTS (SELECT 1 FROM crm_mensagens m WHERE m.conversa_id = c.id AND m.corpo LIKE ?))";
        array_push($parametros, $like, $like, $like, $like, $digitos, '%' . $digitos . '%', '%' . $digitos . '%', $like);
    }

    $stmt = $pdo->prepare(
        'SELECT c.*, cl.nome AS cliente_nome, cl.telefone AS cliente_telefone, cl.data_nascimento AS cliente_nascimento
         FROM crm_conversas c LEFT JOIN clientes cl ON cl.id = c.cliente_id
         WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $ordem . ' LIMIT 200'
    );
    $stmt->execute($parametros);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function crmEtiquetasDasConversas(PDO $pdo, array $ids): array
{
    if ($ids === []) {
        return [];
    }

    $marcadores = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare(
        "SELECT ce.conversa_id, e.id, e.nome, e.cor FROM crm_conversa_etiquetas ce JOIN crm_etiquetas e ON e.id = ce.etiqueta_id
         WHERE ce.conversa_id IN ($marcadores) ORDER BY e.nome"
    );
    $stmt->execute($ids);
    $porConversa = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $porConversa[(int) $linha['conversa_id']][] = $linha;
    }

    return $porConversa;
}

function crmCarregarMensagens(PDO $pdo, int $conversaId): array
{
    // Com a mensagem citada (resposta citando): quem escreveu e o começo do texto, para o balão de citação.
    $stmt = $pdo->prepare(
        'SELECT m.*, q.direcao AS cit_direcao, q.tipo AS cit_tipo, q.corpo AS cit_corpo, q.midia_tipo AS cit_midia_tipo, q.autor_nome AS cit_autor
         FROM crm_mensagens m LEFT JOIN crm_mensagens q ON q.id = m.resposta_a_id
         WHERE m.conversa_id = ? ORDER BY m.id DESC LIMIT 300'
    );
    $stmt->execute([$conversaId]);

    return array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Números do topo e da aba: mensagens não lidas, conversas aguardando e a última mensagem recebida (para o aviso). */
/** Números das abas e do menu. Cada número conta o mesmo que a lista da aba mostra ("Minhas": as que estão comigo). */
function crmContadores(PDO $pdo, int $funcionarioId = 0): array
{
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(c.nao_lidas), 0) AS nao_lidas, COALESCE(SUM(c.nao_lidas > 0), 0) AS conversas_nao_lidas,
            COALESCE(SUM(" . CRM_SQL_AGUARDANDO . "), 0) AS aguardando,
            MIN(CASE WHEN " . CRM_SQL_AGUARDANDO . " THEN c.ultima_msg_cliente_em END) AS espera_desde,
            COALESCE(SUM(c.estado = 'aberta'), 0) AS abertas,
            COALESCE(SUM(c.responsavel_id = ?), 0) AS minhas
         FROM crm_conversas c"
    );
    $stmt->execute([$funcionarioId]);
    $linha = $stmt->fetch(PDO::FETCH_ASSOC);

    $ultima = $pdo->query(
        "SELECT m.id, m.conversa_id, m.tipo, m.corpo, m.midia_tipo, c.nome_contato, c.telefone, c.usuario_social, cl.nome AS cliente_nome
         FROM crm_mensagens m JOIN crm_conversas c ON c.id = m.conversa_id LEFT JOIN clientes cl ON cl.id = c.cliente_id
         WHERE m.direcao = 'entrada' ORDER BY m.id DESC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC) ?: null;

    return [
        'naoLidas' => (int) $linha['nao_lidas'],
        'conversasNaoLidas' => (int) $linha['conversas_nao_lidas'],
        'aguardando' => (int) $linha['aguardando'],
        'abertas' => (int) $linha['abertas'],
        'minhas' => (int) $linha['minhas'],
        'esperaDesde' => $linha['espera_desde'],
        'ultimaEntrada' => $ultima === null ? null : [
            'id' => (int) $ultima['id'],
            'conversa' => (int) $ultima['conversa_id'],
            'nome' => crmNomeConversa($ultima),
            'previa' => mb_substr(crmPreviaMensagem(['direcao' => 'entrada'] + $ultima), 0, 120),
        ],
    ];
}

/**
 * O "painel do dia" que aparece quando nenhuma conversa está aberta. $casa: nome da churrascaria escolhida
 * no topo (null = as duas). A fila de envios é uma só para as duas casas.
 */
function crmPainelDia(PDO $pdo, ?string $casa): array
{
    $hoje = crmHojeYmd();
    $amanha = crmAgoraDt()->modify('+1 day')->format('Y-m-d');
    $casaSql = $casa !== null ? ' AND r.churrascaria = ?' : '';
    $casaParam = $casa !== null ? [$casa] : [];
    $clienteCasaSql = $casa !== null ? ' AND cl.churrascaria = ?' : '';

    $reservas = $pdo->prepare(
        "SELECT COUNT(*) AS total, COALESCE(SUM(r.pessoas), 0) AS pessoas, COALESCE(SUM(r.confirmacao = 'Confirmado'), 0) AS confirmadas
         FROM reservas r WHERE r.data_reserva = ? AND r.status_reserva = 'Reservado'{$casaSql}"
    );
    $reservas->execute(array_merge([$hoje], $casaParam));
    $reservasHoje = $reservas->fetch(PDO::FETCH_ASSOC);
    $reservas->execute(array_merge([$amanha], $casaParam));
    $reservasAmanha = $reservas->fetch(PDO::FETCH_ASSOC);

    $lembretes = $pdo->prepare(
        "SELECT COUNT(*) FROM crm_envios e LEFT JOIN reservas r ON r.id = e.reserva_id
         WHERE e.tipo = 'lembrete' AND e.status = 'enviado' AND e.chave LIKE ?{$casaSql}"
    );
    $lembretes->execute(array_merge(['lembrete:reserva:%:' . $amanha], $casaParam));

    $aniversariantes = $pdo->prepare("SELECT cl.id, cl.nome FROM clientes cl WHERE MONTH(cl.data_nascimento) * 100 + DAY(cl.data_nascimento) = ?{$clienteCasaSql} ORDER BY cl.nome");
    $aniversariantes->execute(array_merge([(int) str_replace('-', '', substr($hoje, 5))], $casaParam)); // mês*100+dia: número, sem comparar texto (collation)
    $semana = [];
    for ($i = 0; $i < 7; $i++) {
        $semana[] = (int) crmAgoraDt()->modify('+' . $i . ' days')->format('nd');
    }
    $aniversariosSemana = $pdo->prepare("SELECT COUNT(*) FROM clientes cl WHERE MONTH(cl.data_nascimento) * 100 + DAY(cl.data_nascimento) IN (" . implode(',', array_fill(0, 7, '?')) . "){$clienteCasaSql}");
    $aniversariosSemana->execute(array_merge($semana, $casaParam));
    $parabens = $pdo->prepare(
        "SELECT COUNT(*) FROM crm_envios e LEFT JOIN clientes cl ON cl.id = e.cliente_id
         WHERE e.tipo = 'aniversario' AND e.status = 'enviado' AND e.enviado_em >= ?{$clienteCasaSql}"
    );
    $parabens->execute(array_merge([$hoje . ' 00:00:00'], $casaParam));

    return [
        'amanha' => $amanha,
        'reservas_hoje' => $reservasHoje,
        'reservas_amanha' => $reservasAmanha,
        'lembretes_amanha' => (int) $lembretes->fetchColumn(),
        'aniversariantes_hoje' => $aniversariantes->fetchAll(PDO::FETCH_ASSOC),
        'aniversarios_semana' => (int) $aniversariosSemana->fetchColumn(),
        'parabens_hoje' => (int) $parabens->fetchColumn(),
        'fila' => (int) $pdo->query("SELECT COUNT(*) FROM crm_envios WHERE status = 'pendente'")->fetchColumn(),
        'agendadas' => crmAgendadasPendentesTotal($pdo),
        'funil_retornos' => crmFunilRetornos($pdo, $casa, 20),
        'pesquisa' => crmPesquisaResumo($pdo, $casa),
        'a_confirmar' => crmReservasAConfirmar($pdo, $casa),
    ];
}

/**
 * Reservas ativas de hoje até depois de amanhã que ainda não foram confirmadas, para a lista do painel do dia.
 * Cada uma vem com 'conversa_id' (conversa do WhatsApp do mesmo telefone, se existir), 'lembrete' (já saiu
 * lembrete pelo CRM) e 'telefone_valido'. Hoje, só as que ainda não passaram do horário.
 */
function crmReservasAConfirmar(PDO $pdo, ?string $casa, int $dias = 2, int $limite = 40): array
{
    $agora = crmAgoraDt();
    $stmt = $pdo->prepare(
        "SELECT r.id, r.nome_cliente, r.telefone, r.churrascaria, r.data_reserva, r.hora_reserva, r.pessoas, r.tipo_reserva,
                (SELECT COUNT(*) FROM crm_envios e WHERE e.reserva_id = r.id AND e.tipo = 'lembrete' AND e.status = 'enviado') AS lembretes
         FROM reservas r
         WHERE r.status_reserva = 'Reservado' AND (r.confirmacao IS NULL OR r.confirmacao <> 'Confirmado')
           AND r.data_reserva BETWEEN ? AND ?" . ($casa !== null ? ' AND r.churrascaria = ?' : '') . "
           AND (r.data_reserva > ? OR r.hora_reserva >= ?)
         ORDER BY r.data_reserva, r.hora_reserva, r.nome_cliente
         LIMIT " . (int) $limite
    );
    $hoje = $agora->format('Y-m-d');
    $parametros = [$hoje, (clone $agora)->modify('+' . $dias . ' days')->format('Y-m-d')];
    if ($casa !== null) {
        $parametros[] = $casa;
    }
    $parametros[] = $hoje;
    $umaHoraAtras = (clone $agora)->modify('-1 hour'); // quem está chegando agora ainda aparece
    $parametros[] = $umaHoraAtras->format('Y-m-d') === $hoje ? $umaHoraAtras->format('H:i:s') : '00:00:00';
    $stmt->execute($parametros);

    $lista = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $reserva) {
        $conversa = crmConversaPorTelefone($pdo, (string) $reserva['telefone']);
        $reserva['conversa_id'] = $conversa !== null ? (int) $conversa['id'] : null;
        $reserva['lembrete'] = (int) $reserva['lembretes'] > 0;
        $reserva['telefone_valido'] = crmChaveTelefone((string) $reserva['telefone']) !== null;
        $lista[] = $reserva;
    }

    return $lista;
}

$conversaAtual = null;
if ($conversaAtualId > 0) {
    $stmt = $pdo->prepare(
        'SELECT c.*, cl.nome AS cliente_nome, cl.telefone AS cliente_telefone, cl.data_nascimento AS cliente_nascimento
         FROM crm_conversas c LEFT JOIN clientes cl ON cl.id = c.cliente_id WHERE c.id = ?'
    );
    $stmt->execute([$conversaAtualId]);
    $conversaAtual = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    // Abrir a conversa marca como lida (na atualização automática, só se a aba está à vista).
    if ($conversaAtual !== null && (!$parcial || ($_GET['visivel'] ?? '') === '1') && (int) $conversaAtual['nao_lidas'] > 0) {
        $pdo->prepare('UPDATE crm_conversas SET nao_lidas = 0 WHERE id = ?')->execute([$conversaAtualId]);
        $conversaAtual['nao_lidas'] = 0;
    }
}

$conversas = crmCarregarLista($pdo, $filtros, $autor['id']);

// Alt+A: abre a primeira conversa da aba (na aba "Aguardando", quem espera há mais tempo).
if (!$parcial && ($_GET['abrir_primeira'] ?? '') === '1' && $conversaAtual === null && $conversas !== []) {
    header('Location: ' . crmUrl($filtros, ['c' => (int) $conversas[0]['id']]));
    exit;
}

// A conversa aberta que não entra no filtro escolhido (ex.: aba "Encerradas" com uma conversa aberta)
// continua no centro, mas não aparece na lista: cada aba mostra só as conversas dela.

$etiquetasPorConversa = crmEtiquetasDasConversas($pdo, array_map(fn ($c) => (int) $c['id'], $conversas));
$reservasProximas = crmMapaReservasProximas($pdo, 7);
$mensagens = $conversaAtual !== null ? crmCarregarMensagens($pdo, $conversaAtualId) : [];
$janelaAtual = $conversaAtual !== null ? crmJanela($conversaAtual) : ['estado' => '', 'ate' => null];
$contadores = crmContadores($pdo, $autor['id']);

if ($parcial) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $htmlLista = crmTelaLista($conversas, $etiquetasPorConversa, $conversaAtual ? $conversaAtualId : null, $filtros, $reservasProximas);
    $htmlMensagens = $conversaAtual !== null ? crmTelaMensagens($mensagens, (string) $conversaAtual['canal']) : '';
    echo json_encode([
        'lista' => $htmlLista,
        'assinaturaLista' => md5($htmlLista),
        'mensagens' => $htmlMensagens,
        'assinaturaMensagens' => md5($htmlMensagens),
        'janela' => $janelaAtual['estado'] . '|' . ($conversaAtual['descadastrado'] ?? ''),
        'naoLidas' => $contadores['naoLidas'],
        'conversasNaoLidas' => $contadores['conversasNaoLidas'],
        'aguardando' => $contadores['aguardando'],
        'abertas' => $contadores['abertas'],
        'minhas' => $contadores['minhas'],
        'ultimaEntrada' => $contadores['ultimaEntrada'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$aviso = $_SESSION['crm_aviso'] ?? null;
unset($_SESSION['crm_aviso']);
$rascunho = '';
if (isset($_SESSION['crm_rascunho']) && $conversaAtual !== null && $_SESSION['crm_rascunho'][0] === $conversaAtualId) {
    $rascunho = $_SESSION['crm_rascunho'][1];
}
unset($_SESSION['crm_rascunho']);
$formReservaSalvo = null;
if (isset($_SESSION['crm_form_reserva']) && $conversaAtual !== null && $_SESSION['crm_form_reserva']['conversa'] === $conversaAtualId) {
    $formReservaSalvo = $_SESSION['crm_form_reserva'];
}
unset($_SESSION['crm_form_reserva']);

$todasEtiquetas = $pdo->query('SELECT * FROM crm_etiquetas ORDER BY nome')->fetchAll(PDO::FETCH_ASSOC);
$templatesAprovados = $pdo->query("SELECT * FROM crm_templates WHERE status = 'APPROVED' AND suportado = 1 ORDER BY nome, idioma")->fetchAll(PDO::FETCH_ASSOC);
$respostasRapidas = $pdo->query('SELECT atalho, texto FROM crm_respostas_rapidas ORDER BY atalho')->fetchAll(PDO::FETCH_ASSOC);
$ajustes = crmAjustes($pdo);
$templateLembrete = crmTemplateFinalidade($pdo, 'lembrete');
$templateAniversario = crmTemplateFinalidade($pdo, 'aniversario');
$templateConfirmacao = crmTemplateFinalidade($pdo, 'confirmacao');
$templateRetomar = crmTemplateFinalidade($pdo, 'retomar');

$clienteAtual = null;
$resumoCliente = crmResumoReservas([]);
$proximaReserva = null;
$etiquetasConversa = [];
$vendasConversa = [];
$oportunidadesConversa = [];
$agendadasConversa = [];
$pesquisaConversa = null;
$lembretesEnviados = [];
$aniversarioCliente = null;
$parabensEnviado = null;
$sugestaoReserva = ['data' => null, 'hora' => null, 'pessoas' => null, 'tipo' => null, 'trecho' => null];
$tiposReserva = [];
$contextoAtual = crmContexto(null, null, null, $autor);
if ($conversaAtual !== null) {
    $clienteAtual = crmBuscarCliente($pdo, $conversaAtual['cliente_id'] !== null ? (int) $conversaAtual['cliente_id'] : null);
    $telefoneReservas = crmTelefoneDaConversa($conversaAtual, $clienteAtual);
    $resumoCliente = crmResumoReservas($telefoneReservas !== '' ? crmReservasDoTelefone($pdo, $telefoneReservas) : []);
    $proximaReserva = $resumoCliente['proximas'][0] ?? null;
    $contextoAtual = crmContexto($conversaAtual, $clienteAtual, $proximaReserva, $autor);
    $lembretesEnviados = crmEnviosPorChave($pdo, array_map('crmChaveLembrete', $resumoCliente['proximas']));
    $oportunidadesConversa = crmFunilDaConversa($pdo, $conversaAtual, $telefoneReservas);
    $agendadasConversa = crmAgendadasDaConversa($pdo, $conversaAtualId);
    $pesquisaConversa = crmPesquisaDaConversa($pdo, $conversaAtualId);
    $aniversarioCliente = crmAniversario($clienteAtual['data_nascimento'] ?? null);
    if ($aniversarioCliente !== null) {
        $chaveParabens = crmChaveParabens($clienteAtual);
        $envioParabens = crmEnviosPorChave($pdo, [$chaveParabens])[$chaveParabens] ?? null;
        $parabensEnviado = $envioParabens !== null && in_array($envioParabens['status'], ['enviado', 'pendente', 'enviando'], true) ? $envioParabens : null;
    }

    $vendasConversa = crmVendasDaConversa($pdo, $conversaAtualId);
    $etiquetasConversa = array_map('intval', array_column($etiquetasPorConversa[$conversaAtualId] ?? [], 'id'));
    if ($etiquetasConversa === []) {
        $stmt = $pdo->prepare('SELECT etiqueta_id FROM crm_conversa_etiquetas WHERE conversa_id = ?');
        $stmt->execute([$conversaAtualId]);
        $etiquetasConversa = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    // Sugestão de reserva: últimas mensagens de texto do cliente (até 3 dias).
    $stmt = $pdo->prepare(
        "SELECT corpo FROM crm_mensagens WHERE conversa_id = ? AND direcao = 'entrada' AND tipo = 'texto' AND criado_em >= ?
         ORDER BY id DESC LIMIT 6"
    );
    $stmt->execute([$conversaAtualId, crmAgoraDt()->modify('-3 days')->format('Y-m-d H:i:s')]);
    $sugestaoReserva = crmSugestaoReserva(array_reverse($stmt->fetchAll(PDO::FETCH_COLUMN)));
    // Sugestão que já virou reserva (mesma data de uma reserva marcada) não aparece de novo.
    foreach ($resumoCliente['proximas'] as $reservaMarcada) {
        if ($sugestaoReserva['data'] !== null && $reservaMarcada['data_reserva'] === $sugestaoReserva['data']) {
            $sugestaoReserva = ['data' => null, 'hora' => null, 'pessoas' => null, 'tipo' => null, 'trecho' => null];
            break;
        }
    }
    $tiposReserva = $pdo->query('SELECT nome FROM tipos_reserva ORDER BY nome')->fetchAll(PDO::FETCH_COLUMN);
    if ($sugestaoReserva['tipo'] !== null && !in_array($sugestaoReserva['tipo'], $tiposReserva, true)) {
        $sugestaoReserva['tipo'] = null;
    }
}

$modoTeste = !crmWhatsappConfigurado() && !crmPaginaConfigurada();
$avisosTecnicos = crmVerAvisosTecnicos();
$mostrarNova = ($_GET['nova'] ?? '') === '1';
// Dados da "Nova conversa" vindos de um atalho ou de um envio que falhou (lidos uma vez).
$novaDados = $mostrarNova && is_array($_SESSION['crm_nova_dados'] ?? null) ? $_SESSION['crm_nova_dados'] : [];
unset($_SESSION['crm_nova_dados']);
$casaCrm = nomeChurrascariaSelecionada(); // casa escolhida no topo (null = as duas)
$painelDia = $conversaAtual === null && !$mostrarNova ? crmPainelDia($pdo, $casaCrm) : null;
$atendimentoHoje = $painelDia !== null ? crmRelatorio($pdo, crmRelPeriodo('hoje'))['cartoes'] : null; // cartão "Atendimento hoje"
$fichaAberta = ($_GET['ficha'] ?? '') === '1';

/** Campos do modelo (seleção + variáveis + prévia), usados na conversa e na nova conversa. */
function crmCamposTemplate(array $templates, string $idPrefixo, ?int $selecionado = null): string
{
    $html = '<label class="crm-campo"><span>Modelo aprovado</span><select name="template_id" class="crm-template-select" data-prefixo="' . e($idPrefixo) . '" required>';
    $html .= '<option value="">Escolha um modelo</option>';
    foreach ($templates as $template) {
        $mapa = array_map(fn ($item) => ['fonte' => $item['fonte'], 'texto' => $item['texto']], crmMapaVariaveis($template));
        $html .= '<option value="' . (int) $template['id'] . '" data-variaveis="' . (int) $template['variaveis'] . '" data-corpo="' . e($template['corpo'])
            . '" data-mapa="' . e(json_encode($mapa, JSON_UNESCAPED_UNICODE)) . '" data-categoria="' . e($template['categoria']) . '"'
            . ($selecionado === (int) $template['id'] ? ' selected' : '') . '>'
            . e($template['nome'] . ' (' . $template['idioma'] . ') · ' . (CRM_CATEGORIAS_TEMPLATE[$template['categoria']] ?? $template['categoria'])
                . (!empty($template['exemplo']) ? ' · exemplo' : '')) . '</option>';
    }
    $html .= '</select></label>';
    $html .= '<div class="crm-template-variaveis" id="' . e($idPrefixo) . '-variaveis"></div>';
    $html .= '<div class="crm-template-previa" id="' . e($idPrefixo) . '-previa" hidden></div>';

    return $html;
}

/** Campos escondidos comuns às ações de uma conversa. */
/**
 * Pessoas ativas da equipe, por id: ['id', 'nome', 'acesso' => pode abrir o CRM agora].
 * Enquanto o CRM for só do desenvolvedor, os outros aparecem na transferência marcados "sem acesso ainda".
 */
function crmEquipe(PDO $pdo): array
{
    static $equipe = null;
    if ($equipe !== null) {
        return $equipe;
    }
    $equipe = [];
    foreach ($pdo->query('SELECT id, nome, usuario, nivel FROM funcionarios WHERE ativo = 1 ORDER BY nome')->fetchAll(PDO::FETCH_ASSOC) as $pessoa) {
        $equipe[(int) $pessoa['id']] = [
            'id' => (int) $pessoa['id'],
            'nome' => (string) $pessoa['nome'],
            'acesso' => (int) $pessoa['nivel'] >= NIVEL_DESENVOLVEDOR && strcasecmp((string) $pessoa['usuario'], USUARIO_DESENVOLVEDOR) === 0,
        ];
    }

    return $equipe;
}

function crmCamposConversa(array $conversa, array $filtros, bool $daFicha = false): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">'
        . '<input type="hidden" name="conversa_id" value="' . (int) $conversa['id'] . '">'
        . ($daFicha ? '<input type="hidden" name="ficha" value="1">' : '')
        . crmCamposFiltro($filtros);
}

function crmDinheiroTela(float $valor): string
{
    return 'R$ ' . number_format($valor, 2, ',', '.');
}

$precoUtilidade = crmConfig()['preco_usd']['UTILITY'] * crmConfig()['dolar'];
$precosReais = array_map(fn ($usd) => round($usd * crmConfig()['dolar'], 4), crmConfig()['preco_usd']);
$configJs = [
    'precos' => $precosReais,
    'conversaId' => $conversaAtual !== null ? $conversaAtualId : null,
    'canal' => $conversaAtual['canal'] ?? null,
    'contexto' => $contextoAtual,
    'respostas' => $respostasRapidas,
    'janela' => $janelaAtual['estado'] . '|' . ($conversaAtual['descadastrado'] ?? ''),
    'janelaAte' => $janelaAtual['ate'] !== null ? (new DateTime($janelaAtual['ate'], new DateTimeZone(CRM_FUSO)))->format(DATE_ATOM) : null,
    'agoraServidor' => (int) round(microtime(true) * 1000),
    'ultimaEntradaId' => $contadores['ultimaEntrada']['id'] ?? 0,
    'csrf' => csrfToken(),
    'modeloRetomar' => $templateRetomar !== null ? (int) $templateRetomar['id'] : null,
    'limite' => ($conversaAtual['canal'] ?? '') === 'whatsapp' ? CRM_LIMITE_TEXTO_WHATSAPP : CRM_LIMITE_TEXTO_PAGINA,
    'limiteUpload' => crmLimiteUpload(),
    'regrasMidia' => $conversaAtual !== null ? array_map(fn ($regra) => ['mimes' => $regra[0], 'maximo' => $regra[1]], crmMidiaRegras($conversaAtual['canal'])) : null,
];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= $contadores['naoLidas'] > 0 ? '(' . $contadores['naoLidas'] . ') ' : '' ?>CRM - Churrascaria Pampulha</title>
    <link rel="stylesheet" href="style.css?v=<?= e(CRM_APP_VERSAO) ?>">
    <link rel="stylesheet" href="crm-relatorios.css?v=20261201-2">
    <?php include __DIR__ . '/pwa-head.php'; ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <?php // Emojis coloridos iguais em qualquer computador (o Windows não desenha bandeiras nem os emojis novos). ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Noto+Color+Emoji&display=swap">
</head>
<body class="pagina-crm">
    <?php include __DIR__ . '/menu-crm.php'; ?>

    <section class="painel-reservas crm-pagina<?= temaCasaraoAtivo() ? ' painel-reservas--casarao' : '' ?>">
        <div class="crm-container">
            <div class="crm-topo">
                <?= crmTelaNavegacao('crm.php', $contadores['aguardando']) ?>
                <div class="crm-topo-ferramentas">
                    <button type="button" class="crm-botao-icone" id="crm-avisos" aria-pressed="false" title="Avisar com som e notificação quando chegar mensagem nova">
                        <i class="fa-regular fa-bell-slash" aria-hidden="true"></i><span class="crm-rotulo-botao">Avisos</span>
                    </button>
                    <button type="button" class="crm-botao-icone" id="crm-atalhos-botao" aria-expanded="false" aria-controls="crm-atalhos" title="Atalhos de teclado (tecla ?)">
                        <i class="fa-regular fa-keyboard" aria-hidden="true"></i><span class="sr-only">Atalhos de teclado</span>
                    </button>
                </div>
            </div>
            <div class="crm-atalhos" id="crm-atalhos" hidden>
                <strong>Atalhos</strong>
                <ul>
                    <li><kbd>Ctrl</kbd> + <kbd>K</kbd> buscar conversa</li>
                    <li><kbd>Alt</kbd> + <kbd>↓</kbd> / <kbd>↑</kbd> próxima / anterior</li>
                    <li><kbd>Alt</kbd> + <kbd>A</kbd> primeira conversa aguardando</li>
                    <li><kbd>Alt</kbd> + <kbd>I</kbd> volta ao Início (painel do dia)</li>
                    <li><kbd>:</kbd> + nome (ex.: <kbd>:joinha</kbd>) sugere emojis</li>
                    <li><kbd>Enter</kbd> envia · <kbd>Shift</kbd> + <kbd>Enter</kbd> quebra a linha</li>
                    <li><kbd>/</kbd> no começo da mensagem: respostas rápidas</li>
                    <li><kbd>Esc</kbd> fecha listas e a ficha</li>
                </ul>
            </div>

            <?php if ($modoTeste && $avisosTecnicos): ?>
                <p class="crm-faixa crm-faixa--aviso"><i class="fa-solid fa-flask"></i> <span><strong>Modo de teste:</strong> as credenciais da Meta ainda não estão no config.php, então nada sai para o WhatsApp, Messenger ou Instagram (as mensagens ficam como "simulada"). Use o simulador em <a href="crm-configuracoes.php#simulador">Ajustes do CRM</a>.</span></p>
            <?php endif; ?>
            <?php if ($aviso !== null): ?>
                <p class="crm-faixa crm-faixa--<?= $aviso['tipo'] === 'ok' ? 'ok' : 'erro' ?>" role="status" id="crm-aviso-pagina" data-tipo="<?= $aviso['tipo'] === 'ok' ? 'ok' : 'erro' ?>"><i class="fa-solid <?= $aviso['tipo'] === 'ok' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i> <span><?= e($aviso['texto']) ?></span></p>
            <?php endif; ?>

            <div class="crm-layout<?= $conversaAtual !== null && !$mostrarNova ? ' crm-layout--com-conversa' : '' ?><?= $mostrarNova ? ' crm-layout--nova' : '' ?><?= $fichaAberta ? ' crm-ficha-aberta' : '' ?>" id="crm-layout">
                <!-- Coluna 1: lista de conversas -->
                <aside class="crm-coluna crm-coluna-lista" aria-label="Conversas">
                    <div class="crm-lista-cabecalho">
                        <h2><i class="fa-solid fa-comments"></i> Conversas</h2>
                        <div class="crm-lista-acoes">
                            <?php // Início: volta ao painel do dia (sem conversa aberta), mantendo os filtros da lista. ?>
                            <?php $noInicio = $conversaAtual === null && !$mostrarNova; ?>
                            <a class="btn btn-sm crm-botao-inicio<?= $noInicio ? ' is-ativo' : '' ?>" href="<?= e(crmUrl($filtros)) ?>" title="Painel do dia (Alt + I)"<?= $noInicio ? ' aria-current="page"' : '' ?>><i class="fa-solid fa-house"></i>Início</a>
                            <a class="btn btn-primary btn-sm" href="<?= e(crmUrl($filtros, ['nova' => 1])) ?>"><i class="fa-solid fa-plus"></i>Nova conversa</a>
                        </div>
                    </div>

                    <?php // Trocar de aba, canal, etiqueta ou buscar não fecha a conversa aberta (mesmo que ela saia da lista). ?>
                    <?php $manterConversa = $conversaAtual !== null && !$mostrarNova ? ['c' => $conversaAtualId] : []; ?>
                    <form method="GET" action="crm.php" class="crm-filtros" role="search">
                        <input type="search" name="busca" id="crm-busca" value="<?= e($filtros['busca']) ?>" placeholder="Buscar nome, telefone ou mensagem (Ctrl+K)" aria-label="Buscar conversas">
                        <div class="crm-filtros-linha">
                            <select name="canal" aria-label="Canal" onchange="this.form.submit()">
                                <option value="">Todos os canais</option>
                                <?php foreach (CRM_CANAIS as $chaveCanal => $rotuloCanal): ?>
                                    <?php $contasFiltro = crmContasDoCanal($chaveCanal); ?>
                                    <option value="<?= e($chaveCanal) ?>"<?= $filtros['canal'] === $chaveCanal ? ' selected' : '' ?>><?= e($rotuloCanal) ?><?= count($contasFiltro) > 1 ? ' (todas as contas)' : '' ?></option>
                                    <?php if (count($contasFiltro) > 1): ?>
                                        <?php foreach ($contasFiltro as $contaFiltro): ?>
                                            <option value="<?= e($chaveCanal . ':' . $contaFiltro['indice']) ?>"<?= $filtros['canal'] === $chaveCanal . ':' . $contaFiltro['indice'] ? ' selected' : '' ?>>&nbsp;&nbsp;· <?= e($contaFiltro['nome']) ?></option>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($todasEtiquetas !== []): ?>
                                <select name="etiqueta" aria-label="Etiqueta" onchange="this.form.submit()">
                                    <option value="">Todas as etiquetas</option>
                                    <?php foreach ($todasEtiquetas as $etiqueta): ?>
                                        <option value="<?= (int) $etiqueta['id'] ?>"<?= $filtros['etiqueta'] === (int) $etiqueta['id'] ? ' selected' : '' ?>><?= e($etiqueta['nome']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php endif; ?>
                        </div>
                        <input type="hidden" name="aba" value="<?= e($filtros['aba']) ?>">
                        <?php if ($manterConversa !== []): ?><input type="hidden" name="c" value="<?= (int) $manterConversa['c'] ?>"><?php endif; ?>
                    </form>

                    <nav class="crm-abas" aria-label="Situação">
                        <?php foreach ($abasCrm as $chaveAba => $rotuloAba): ?>
                            <?php
                            $abaAtiva = ($filtros['aba'] === '' ? 'todas' : $filtros['aba']) === $chaveAba;
                            $contadorAba = [
                                'aguardando' => $contadores['aguardando'],
                                'nao_lidas' => $contadores['conversasNaoLidas'],
                                'abertas' => $contadores['abertas'],
                                'minhas' => $contadores['minhas'],
                            ][$chaveAba] ?? null;
                            ?>
                            <a href="<?= e(crmUrl(array_merge($filtros, ['aba' => $chaveAba === 'todas' ? '' : $chaveAba]), $manterConversa)) ?>" class="crm-aba<?= $abaAtiva ? ' is-ativa' : '' ?>"<?= $abaAtiva ? ' aria-current="true"' : '' ?> data-aba="<?= e($chaveAba) ?>">
                                <?= e($rotuloAba) ?><?php if ($contadorAba !== null): ?> <span class="crm-aba-contador<?= in_array($chaveAba, ['abertas', 'minhas'], true) ? ' crm-aba-contador--neutro' : '' ?>" data-contador-aba="<?= e($chaveAba) ?>"<?= $contadorAba === 0 ? ' hidden' : '' ?>><?= $contadorAba ?></span><?php endif; ?>
                            </a>
                        <?php endforeach; ?>
                    </nav>

                    <?php $htmlLista = crmTelaLista($conversas, $etiquetasPorConversa, $conversaAtual ? $conversaAtualId : null, $filtros, $reservasProximas); ?>
                    <div id="crm-lista" class="crm-lista" data-assinatura="<?= md5($htmlLista) ?>">
                        <?= $htmlLista ?>
                    </div>
                </aside>

                <!-- Coluna 2: a conversa -->
                <main class="crm-coluna crm-coluna-conversa" aria-label="Conversa">
                    <?php if ($mostrarNova): ?>
                        <div class="crm-cartao">
                            <div class="crm-conversa-cabecalho">
                                <a class="crm-voltar" href="<?= e(crmUrl($filtros)) ?>"><i class="fa-solid fa-arrow-left"></i> Voltar</a>
                                <h3><i class="fa-brands fa-whatsapp"></i> Nova conversa no WhatsApp</h3>
                            </div>
                            <p class="crm-ajuda">Pelas regras da Meta, a empresa só começa conversa pelo WhatsApp com um <strong>modelo aprovado</strong> (cobrado por mensagem). Messenger e Instagram não permitem iniciar conversa: só responder.</p>
                            <?php if ($templatesAprovados === []): ?>
                                <p class="crm-faixa crm-faixa--aviso"><i class="fa-solid fa-circle-info"></i> <span>Nenhum modelo aprovado sincronizado. Crie os modelos no Gerenciador do WhatsApp da Meta e clique em "Sincronizar modelos" em <a href="crm-configuracoes.php#modelos">Ajustes do CRM</a> (no modo de teste, use "Criar modelos de exemplo").</span></p>
                            <?php else: ?>
                                <form method="POST" action="crm.php" class="crm-form" id="crm-form-nova">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                    <input type="hidden" name="acao" value="nova_conversa">
                                    <?= crmCamposFiltro($filtros) ?>
                                    <div class="crm-busca-cliente">
                                        <label class="crm-campo"><span>Buscar cliente cadastrado (opcional)</span>
                                            <input type="search" id="crm-nova-busca" placeholder="Nome ou telefone" autocomplete="off"></label>
                                        <ul id="crm-nova-resultado" class="crm-resultado-clientes"></ul>
                                    </div>
                                    <label class="crm-campo"><span>Telefone (com DDD)</span><input type="tel" name="telefone" id="crm-nova-telefone" required placeholder="(31) 9XXXX-XXXX" autocomplete="off" value="<?= e((string) ($novaDados['telefone'] ?? '')) ?>"></label>
                                    <label class="crm-campo"><span>Nome (opcional)</span><input type="text" name="nome" id="crm-nova-nome" maxlength="200" value="<?= e((string) ($novaDados['nome'] ?? '')) ?>"></label>
                                    <?php $opcoesContaNova = crmOpcoesContas('whatsapp'); ?>
                                    <?php if ($opcoesContaNova !== ''): ?>
                                        <label class="crm-campo"><span>Enviar pelo número</span><select name="conta"><?= $opcoesContaNova ?></select></label>
                                    <?php endif; ?>
                                    <?= crmCamposTemplate($templatesAprovados, 'nova') ?>
                                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-paper-plane"></i>Enviar modelo</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php elseif ($conversaAtual === null): ?>
                        <div class="crm-painel-dia">
                            <h3><i class="fa-solid fa-sun"></i> <?= e(crmSaudacao()) ?>, <?= e(crmPrimeiroNome($autor['nome']) ?: 'equipe') ?>! Hoje é <?= e(crmDataExtenso(crmHojeYmd())) ?>.</h3>
                            <p class="crm-ajuda crm-painel-casa"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> Reservas e aniversários: <strong><?= e($casaCrm ?? "as duas casas") ?></strong> (troque no topo da página). As conversas são de todas as casas.</p>
                            <div class="crm-cartoes-dia">
                                <a class="crm-cartao-dia<?= $contadores['aguardando'] > 0 ? ' crm-cartao-dia--alerta' : '' ?>" href="<?= e(crmUrl(['aba' => 'aguardando'])) ?>">
                                    <i class="fa-regular fa-hourglass-half" aria-hidden="true"></i>
                                    <strong data-contador-painel="aguardando"><?= $contadores['aguardando'] ?></strong>
                                    <span>esperando resposta<?= $contadores['esperaDesde'] !== null ? ' (a mais antiga há ' . e(crmTempoDesde($contadores['esperaDesde'])) . ')' : '' ?></span>
                                </a>
                                <a class="crm-cartao-dia" href="<?= e(crmUrl(['aba' => 'nao_lidas'])) ?>">
                                    <i class="fa-regular fa-envelope" aria-hidden="true"></i>
                                    <strong data-contador-painel="naoLidas"><?= $contadores['naoLidas'] ?></strong>
                                    <span>mensagens não lidas</span>
                                </a>
                                <a class="crm-cartao-dia" href="crm-relatorios.php?periodo=hoje">
                                    <i class="fa-solid fa-chart-line" aria-hidden="true"></i>
                                    <strong><?= (int) $atendimentoHoje['respostas'] ?></strong>
                                    <span>respostas hoje · <?= (int) $atendimentoHoje['atendidos'] ?> contato(s) atendido(s) · 1ª resposta em <?= e(crmRelDuracao($atendimentoHoje['primeira_media'])) ?></span>
                                    <em>Ver relatórios <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></em>
                                </a>
                                <?php $urlReservasHoje = crmUrlSite('painel-reservas.php?' . http_build_query(['data' => crmHojeYmd()] + ($casaCrm === null ? ['casas' => 'ambas'] : []))); ?>
                                <a class="crm-cartao-dia"<?= $urlReservasHoje !== null ? ' href="' . e($urlReservasHoje) . '" target="_blank" rel="noopener" title="Abre o sistema de reservas"' : '' ?>>
                                    <i class="fa-solid fa-utensils" aria-hidden="true"></i>
                                    <strong><?= (int) $painelDia['reservas_hoje']['total'] ?></strong>
                                    <span>reservas hoje · <?= (int) $painelDia['reservas_hoje']['pessoas'] ?> pessoas · <?= (int) $painelDia['reservas_hoje']['confirmadas'] ?> confirmadas</span>
                                </a>
                                <?php $pendentesAmanha = (int) $painelDia['reservas_amanha']['total'] - (int) $painelDia['reservas_amanha']['confirmadas']; ?>
                                <a class="crm-cartao-dia<?= $pendentesAmanha > 0 && $painelDia['lembretes_amanha'] === 0 ? ' crm-cartao-dia--acao' : '' ?>" href="crm-envios.php?<?= e(http_build_query(['aba' => 'lembretes', 'data' => $painelDia['amanha'], 'casa' => (string) $casaCrm])) ?>">
                                    <i class="fa-solid fa-bell" aria-hidden="true"></i>
                                    <strong><?= $pendentesAmanha ?></strong>
                                    <span>reservas de amanhã a confirmar · <?= $painelDia['lembretes_amanha'] ?> lembrete(s) enviado(s)</span>
                                    <em>Enviar lembretes <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></em>
                                </a>
                                <a class="crm-cartao-dia<?= $painelDia['aniversariantes_hoje'] !== [] && $painelDia['parabens_hoje'] === 0 ? ' crm-cartao-dia--acao' : '' ?>" href="crm-envios.php?<?= e(http_build_query(['aba' => 'aniversariantes', 'periodo' => 'hoje', 'casa' => (string) $casaCrm])) ?>">
                                    <i class="fa-solid fa-cake-candles" aria-hidden="true"></i>
                                    <strong><?= count($painelDia['aniversariantes_hoje']) ?></strong>
                                    <span>
                                        aniversariante(s) hoje<?= $painelDia['aniversariantes_hoje'] !== [] ? ': ' . e(implode(', ', array_map(fn ($c) => crmPrimeiroNome((string) $c['nome']), array_slice($painelDia['aniversariantes_hoje'], 0, 4)))) . (count($painelDia['aniversariantes_hoje']) > 4 ? '...' : '') : '' ?>
                                        · <?= $painelDia['aniversarios_semana'] ?> nos próximos 7 dias
                                    </span>
                                    <em>Enviar parabéns <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></em>
                                </a>
                                <a class="crm-cartao-dia<?= $painelDia['funil_retornos'] !== [] ? ' crm-cartao-dia--alerta' : '' ?>" href="crm-funil.php">
                                    <i class="fa-solid fa-filter-circle-dollar" aria-hidden="true"></i>
                                    <strong><?= count($painelDia['funil_retornos']) ?></strong>
                                    <span>retorno(s) do funil hoje/atrasados<?= $painelDia['funil_retornos'] !== [] ? ': ' . e(implode(', ', array_map(fn ($o) => crmPrimeiroNome((string) $o['nome']) ?: (string) $o['nome'], array_slice($painelDia['funil_retornos'], 0, 3)))) : '' ?></span>
                                    <em>Abrir funil de eventos <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></em>
                                </a>
                                <a class="crm-cartao-dia<?= $painelDia['pesquisa']['alertas_abertos'] > 0 ? ' crm-cartao-dia--acao' : '' ?>" href="crm-envios.php?aba=pesquisa">
                                    <i class="fa-solid fa-star" aria-hidden="true"></i>
                                    <strong><?= $painelDia['pesquisa']['alertas_abertos'] > 0 ? (int) $painelDia['pesquisa']['alertas_abertos'] : ($painelDia['pesquisa']['media'] !== null ? e(number_format($painelDia['pesquisa']['media'], 1, ',', '.')) . '/5' : '0') ?></strong>
                                    <span><?= $painelDia['pesquisa']['alertas_abertos'] > 0 ? 'alerta(s) de satisfação para o gerente' : 'pesquisa de satisfação · ' . (int) $painelDia['pesquisa']['respondidas'] . ' resposta(s)' ?></span>
                                    <em>Ver pesquisas <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></em>
                                </a>
                                <a class="crm-cartao-dia" href="crm-configuracoes.php#automacoes">
                                    <i class="fa-solid fa-robot" aria-hidden="true"></i>
                                    <strong><?= ($ajustes['auto_lembrete'] === '1') + ($ajustes['auto_aniversario'] === '1') + ($ajustes['auto_pesquisa'] === '1') + ($ajustes['ausencia_ativa'] === '1') + ($ajustes['menu_auto'] === '1') ?>/5</strong>
                                    <span>automações ligadas<?= $painelDia['fila'] > 0 ? ' · ' . $painelDia['fila'] . ' na fila' : '' ?><?= $painelDia['agendadas'] > 0 ? ' · ' . $painelDia['agendadas'] . ' agendada(s)' : '' ?><?= $ajustes['cron_ultima_execucao'] !== '' ? ' · cron ' . e(crmFormatarDataHora($ajustes['cron_ultima_execucao'], true)) : '' ?></span>
                                </a>
                            </div>
                            <?php $aConfirmar = $painelDia['a_confirmar']; ?>
                            <div class="crm-a-confirmar" id="crm-a-confirmar">
                                <h4><i class="fa-regular fa-calendar-check" aria-hidden="true"></i> Reservas sem confirmação <span class="crm-ajuda">hoje, amanhã e depois de amanhã<?= count($aConfirmar) >= 40 ? ' · mostrando as 40 primeiras' : '' ?></span></h4>
                                <?php if ($aConfirmar === []): ?>
                                    <p class="crm-vazio">Nenhuma reserva esperando confirmação nos próximos dias.</p>
                                <?php else: ?>
                                    <ul class="crm-a-confirmar-lista">
                                        <?php $diaAnterior = null; ?>
                                        <?php foreach ($aConfirmar as $reserva): ?>
                                            <?php if ($reserva['data_reserva'] !== $diaAnterior): $diaAnterior = $reserva['data_reserva']; ?>
                                                <li class="crm-a-confirmar-dia"><?= e(crmDataExtenso((string) $reserva['data_reserva'], true)) ?></li>
                                            <?php endif; ?>
                                            <li class="crm-a-confirmar-item">
                                                <span class="crm-a-confirmar-hora"><?= e(crmHoraFalada((string) $reserva['hora_reserva'])) ?></span>
                                                <span class="crm-a-confirmar-info">
                                                    <strong><?= e((string) $reserva['nome_cliente']) ?></strong>
                                                    <span><?= (int) $reserva['pessoas'] ?> pessoa(s)<?= $reserva['tipo_reserva'] ? ' · ' . e((string) $reserva['tipo_reserva']) : '' ?><?= $casaCrm === null ? ' · ' . e((string) $reserva['churrascaria']) : '' ?><?= $reserva['lembrete'] ? ' · <span class="crm-selo-mini">lembrete enviado</span>' : '' ?></span>
                                                </span>
                                                <?php if (!$reserva['telefone_valido']): ?>
                                                    <span class="crm-ajuda" title="Corrija o telefone no cadastro da reserva">sem telefone válido</span>
                                                <?php elseif ($reserva['conversa_id'] !== null): ?>
                                                    <a class="btn btn-outline btn-sm" href="<?= e(crmUrl($filtros, ['c' => $reserva['conversa_id']])) ?>"><i class="fa-brands fa-whatsapp"></i>Abrir conversa</a>
                                                <?php else: ?>
                                                    <a class="btn btn-outline btn-sm" href="crm.php?<?= e(http_build_query(['abrir_reserva' => (int) $reserva['id']])) ?>" title="Não há conversa com este número: abre a Nova conversa (modelo aprovado)"><i class="fa-brands fa-whatsapp"></i>Conversar</a>
                                                <?php endif; ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </div>
                            <p class="crm-ajuda crm-dica-teclado"><i class="fa-regular fa-keyboard"></i> <kbd>Ctrl</kbd>+<kbd>K</kbd> busca · <kbd>Alt</kbd>+<kbd>A</kbd> abre quem espera há mais tempo · <kbd>?</kbd> mostra todos os atalhos</p>
                        </div>
                    <?php else: ?>
                        <div class="crm-conversa-cabecalho">
                            <a class="crm-voltar" href="<?= e(crmUrl($filtros)) ?>"><i class="fa-solid fa-arrow-left"></i> <span class="sr-only">Voltar para a lista</span></a>
                            <div class="crm-conversa-titulo">
                                <h3><?= e(crmNomeConversa($conversaAtual)) ?></h3>
                                <p>
                                    <?= crmSeloCanal($conversaAtual['canal']) ?>
                                    <?php $nomeContaAtual = crmNomeConta((string) $conversaAtual['canal'], (string) $conversaAtual['conta']); ?>
                                    <?php if ($nomeContaAtual !== ''): ?><span class="crm-selo crm-selo--conta" title="Conta que recebeu e que responde esta conversa"><?= e($nomeContaAtual) ?></span><?php endif; ?>
                                    <?php if ($conversaAtual['telefone']): ?> · <?= e($conversaAtual['telefone']) ?><?php endif; ?>
                                    <?php if ($conversaAtual['usuario_social']): ?> · @<?= e($conversaAtual['usuario_social']) ?><?php endif; ?>
                                    <?php if ($conversaAtual['responsavel_nome']): ?> · <i class="fa-solid fa-headset"></i> <?= e($conversaAtual['responsavel_nome']) ?><?php endif; ?>
                                </p>
                                <?php $selosConversa = crmSelosCliente($conversaAtual, $reservasProximas, true); ?>
                                <?php if ($selosConversa !== ''): ?><div class="crm-conversa-selos"><?= $selosConversa ?></div><?php endif; ?>
                            </div>
                            <div class="crm-conversa-acoes">
                                <?php
                                $botoesConversa = [];
                                if ((int) ($conversaAtual['responsavel_id'] ?? 0) !== $autor['id']) {
                                    $botoesConversa[] = ['assumir', 'fa-hand', 'Assumir'];
                                }
                                $botoesConversa[] = $conversaAtual['estado'] === 'aberta' ? ['encerrar', 'fa-circle-check', 'Encerrar'] : ['reabrir', 'fa-rotate-left', 'Reabrir'];
                                $botoesConversa[] = ['nao_lida', 'fa-envelope', 'Marcar como não lida'];
                                ?>
                                <?php foreach ($botoesConversa as [$acaoBotao, $iconeBotao, $rotuloBotao]): ?>
                                    <form method="POST" action="crm.php"<?= $acaoBotao === 'encerrar' ? ' onsubmit="return confirm(\'Encerrar esta conversa?\')"' : '' ?>>
                                        <input type="hidden" name="acao" value="<?= e($acaoBotao) ?>">
                                        <?= crmCamposConversa($conversaAtual, $filtros) ?>
                                        <button type="submit" class="btn btn-outline btn-sm" title="<?= e($rotuloBotao) ?>"><i class="fa-solid <?= e($iconeBotao) ?>"></i><span class="crm-rotulo-botao"><?= e($rotuloBotao) ?></span></button>
                                    </form>
                                <?php endforeach; ?>
                                <?php $responsavelAtual = (int) ($conversaAtual['responsavel_id'] ?? 0); ?>
                                <details class="crm-transferir" id="crm-transferir">
                                    <summary class="btn btn-outline btn-sm" title="Transferir para outra pessoa da equipe"><i class="fa-solid fa-right-left"></i><span class="crm-rotulo-botao">Transferir</span></summary>
                                    <form method="POST" action="crm.php" class="crm-transferir-painel">
                                        <input type="hidden" name="acao" value="transferir">
                                        <?= crmCamposConversa($conversaAtual, $filtros) ?>
                                        <p class="crm-transferir-titulo"><i class="fa-solid fa-right-left"></i> Transferir conversa</p>
                                        <p class="crm-ajuda">Está com <strong><?= e($conversaAtual['responsavel_nome'] ?: 'ninguém (na fila)') ?></strong>.</p>
                                        <label class="crm-campo">Para quem
                                            <select name="para_id" required>
                                                <option value="" disabled selected>Escolha…</option>
                                                <?php foreach (crmEquipe($pdo) as $pessoa): ?>
                                                    <option value="<?= (int) $pessoa['id'] ?>"<?= $pessoa['id'] === $responsavelAtual ? ' disabled' : '' ?>><?= e($pessoa['nome']) ?><?= $pessoa['id'] === $autor['id'] ? ' (você)' : '' ?><?= $pessoa['id'] === $responsavelAtual ? ' · está com a conversa' : '' ?><?= !$pessoa['acesso'] ? ' · sem acesso ao CRM ainda' : '' ?></option>
                                                <?php endforeach; ?>
                                                <?php if ($responsavelAtual > 0): ?><option value="0">Ninguém (devolver para a fila)</option><?php endif; ?>
                                            </select>
                                        </label>
                                        <label class="crm-campo">Recado <span class="crm-ajuda">(opcional, vira nota interna)</span>
                                            <textarea name="recado" rows="2" maxlength="500" placeholder="Ex.: quer orçamento para 40 pessoas no dia 20"></textarea>
                                        </label>
                                        <div class="crm-transferir-botoes">
                                            <button type="button" class="btn btn-outline btn-sm" data-fechar-transferir>Cancelar</button>
                                            <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-right-left"></i>Transferir</button>
                                        </div>
                                    </form>
                                </details>
                                <button type="button" class="btn btn-outline btn-sm crm-botao-ficha" data-alternar-ficha title="Ficha do contato e reservas"><i class="fa-solid fa-id-card"></i><span class="crm-rotulo-botao">Ficha</span></button>
                            </div>
                        </div>

                        <?php $htmlMensagens = crmTelaMensagens($mensagens, (string) $conversaAtual['canal']); ?>
                        <div id="crm-mensagens" class="crm-mensagens" aria-live="polite" data-assinatura="<?= md5($htmlMensagens) ?>">
                            <?= $htmlMensagens ?>
                        </div>

                        <div class="crm-compositor" id="crm-compositor">
                            <?php if ($agendadasConversa !== []): ?>
                                <div class="crm-agendadas-barra" aria-label="Mensagens agendadas">
                                    <?php foreach ($agendadasConversa as $ag): ?>
                                        <div class="crm-agendada-item<?= $ag['status'] === 'falhou' ? ' is-falhou' : '' ?>">
                                            <i class="fa-regular <?= $ag['status'] === 'falhou' ? 'fa-circle-xmark' : 'fa-clock' ?>" aria-hidden="true"></i>
                                            <div class="crm-agendada-info">
                                                <strong><?= $ag['status'] === 'falhou' ? 'Agendamento falhou' : 'Agendada para ' . e(crmFormatarDataHora((string) $ag['enviar_em'])) ?></strong>
                                                <?php if (!empty($ag['template_nome'])): ?><span class="crm-selo crm-selo--azul">modelo <?= e($ag['template_nome']) ?></span><?php endif; ?>
                                                <?php if (!empty($ag['cancelar_se_responder']) && $ag['status'] === 'pendente'): ?><span class="crm-ajuda">· cancela se responder</span><?php endif; ?>
                                                <span><?= e(mb_strimwidth((string) $ag['texto'], 0, 100, '…')) ?><?= $ag['status'] === 'falhou' && $ag['erro'] ? ' — ' . e($ag['erro']) : '' ?></span>
                                            </div>
                                            <?php if ($ag['status'] === 'pendente'): ?>
                                                <form method="POST" action="crm.php" class="crm-form-agendada-cancelar" onsubmit="return confirm('Cancelar esta mensagem agendada?')">
                                                    <input type="hidden" name="acao" value="cancelar_agendada">
                                                    <input type="hidden" name="agendada_id" value="<?= (int) $ag['id'] ?>">
                                                    <?= crmCamposConversa($conversaAtual, $filtros) ?>
                                                    <button type="submit" class="crm-botao-mini crm-botao-mini--vermelho" title="Cancelar agendamento"><i class="fa-solid fa-xmark"></i> Cancelar</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($conversaAtual['descadastrado'])): ?>
                                <p class="crm-faixa crm-faixa--erro"><i class="fa-solid fa-ban"></i> <span>Este contato pediu para não receber mensagens (em <?= e(crmFormatarDataHora($conversaAtual['descadastrado_em'])) ?>). Nada sai para ele.</span></p>
                                <form method="POST" action="crm.php" onsubmit="return confirm('Reativar os envios? Faça isso só se o contato pediu para voltar a receber mensagens.')">
                                    <input type="hidden" name="acao" value="reativar_envios">
                                    <?= crmCamposConversa($conversaAtual, $filtros) ?>
                                    <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-rotate-left"></i>Reativar envios</button>
                                </form>
                            <?php else: ?>
                                <?php if ($janelaAtual['estado'] === 'aberta'): ?>
                                    <p class="crm-janela crm-janela--aberta" data-janela-ate="<?= e($configJs['janelaAte']) ?>"><i class="fa-regular fa-clock"></i> <span>Resposta livre até <?= e(crmFormatarDataHora($janelaAtual['ate'])) ?></span></p>
                                <?php elseif ($janelaAtual['estado'] === 'human_agent'): ?>
                                    <p class="crm-janela crm-janela--alerta" data-janela-ate="<?= e($configJs['janelaAte']) ?>"><i class="fa-solid fa-user-clock"></i> <span>Passou de 24 h: a resposta sai como <strong>atendimento humano</strong> (etiqueta HUMAN_AGENT da Meta) até <?= e(crmFormatarDataHora($janelaAtual['ate'])) ?>. Use só para responder o que a pessoa perguntou.</span></p>
                                <?php elseif ($conversaAtual['canal'] === 'whatsapp'): ?>
                                    <p class="crm-janela crm-janela--fechada"><i class="fa-solid fa-lock"></i> <span>Passou o prazo de 24 h da última mensagem do cliente: pelo WhatsApp, só com modelo aprovado.</span>
                                        <?php if ($templateRetomar !== null): ?>
                                            <button type="button" class="crm-link-botao crm-link-botao--acao" data-usar-modelo="<?= (int) $templateRetomar['id'] ?>"><i class="fa-solid fa-rotate-right"></i> Retomar com "<?= e($templateRetomar['nome']) ?>"</button>
                                        <?php endif; ?>
                                    </p>
                                <?php else: ?>
                                    <p class="crm-janela crm-janela--fechada"><i class="fa-solid fa-lock"></i> <span>Prazo encerrado: pelo <?= e(CRM_CANAIS[$conversaAtual['canal']]) ?>, só dá para responder quando a pessoa escrever de novo.</span></p>
                                <?php endif; ?>

                                <?php if ($janelaAtual['estado'] !== 'fechada'): ?>
                                    <?php // Arquivo escolhido (foto, figurinha, áudio, vídeo, documento): prévia antes de enviar (crm.js). ?>
                                    <div class="crm-citando" id="crm-citando" hidden>
                                        <i class="fa-solid fa-reply" aria-hidden="true"></i>
                                        <div class="crm-citando-texto"><strong id="crm-citando-quem"></strong><span id="crm-citando-previa"></span></div>
                                        <button type="button" class="crm-botao-ferramenta" id="crm-citando-cancelar" title="Não citar (Esc)" aria-label="Não citar"><i class="fa-solid fa-xmark"></i></button>
                                    </div>
                                    <div class="crm-anexo-previa" id="crm-anexo-previa" hidden aria-live="polite"></div>
                                    <div class="crm-gravacao" id="crm-gravacao" hidden role="status" aria-live="polite">
                                        <button type="button" class="crm-botao-ferramenta crm-gravacao-descartar" id="crm-gravacao-descartar" title="Descartar o áudio (Esc)" aria-label="Descartar o áudio"><i class="fa-solid fa-trash-can"></i></button>
                                        <span class="crm-gravacao-ponto" aria-hidden="true"></span>
                                        <span class="crm-gravacao-tempo" id="crm-gravacao-tempo">0:00</span>
                                        <span class="crm-gravacao-onda" id="crm-gravacao-onda" aria-hidden="true"></span>
                                        <button type="button" class="btn btn-primary btn-sm crm-gravacao-enviar" id="crm-gravacao-enviar" title="Parar e enviar (Enter)"><i class="fa-solid fa-paper-plane"></i> Enviar áudio</button>
                                    </div>
                                    <form method="POST" action="crm.php" class="crm-form-envio" id="crm-form-envio" enctype="multipart/form-data">
                                        <input type="hidden" name="acao" value="enviar_texto">
                                        <input type="hidden" name="resposta_a" id="crm-resposta-a" value="">
                                        <?= crmCamposConversa($conversaAtual, $filtros) ?>
                                        <div class="crm-respostas-rapidas" id="crm-respostas-rapidas" hidden role="listbox" aria-label="Respostas rápidas"></div>
                                        <div class="crm-figurinhas" id="crm-figurinhas" hidden role="dialog" aria-label="Figurinhas">
                                            <div class="crm-figurinhas-topo">
                                                <strong><i class="fa-regular fa-note-sticky"></i> Figurinhas</strong>
                                                <button type="button" class="crm-link-botao" id="crm-criar-figurinha"><i class="fa-solid fa-wand-magic-sparkles"></i> Criar de uma imagem</button>
                                            </div>
                                            <div class="crm-figurinhas-grade" id="crm-figurinhas-grade"></div>
                                            <?php if ($conversaAtual['canal'] !== 'whatsapp'): ?>
                                                <p class="crm-ajuda">No <?= e(CRM_CANAIS[$conversaAtual['canal']]) ?> a figurinha chega como imagem (a API da Meta não envia figurinha por aqui).</p>
                                            <?php endif; ?>
                                        </div>
                                        <div class="crm-ferramentas">
                                            <button type="button" class="crm-botao-ferramenta" id="crm-botao-respostas" title="Respostas rápidas (/)" aria-label="Respostas rápidas"><i class="fa-solid fa-bolt"></i></button>
                                            <button type="button" class="crm-botao-ferramenta" id="crm-botao-anexo" title="Enviar foto, vídeo, áudio ou documento (ou arraste/cole na conversa)" aria-label="Anexar arquivo"><i class="fa-solid fa-paperclip"></i></button>
                                            <button type="button" class="crm-botao-ferramenta" id="crm-botao-emojis" title="Emojis (ou digite : e o nome, ex.: :joinha)" aria-label="Emojis" aria-expanded="false" aria-controls="crm-emojis"><i class="fa-regular fa-face-smile"></i></button>
                                            <button type="button" class="crm-botao-ferramenta" id="crm-botao-figurinhas" title="Figurinhas" aria-label="Figurinhas" aria-expanded="false" aria-controls="crm-figurinhas"><i class="fa-regular fa-note-sticky"></i></button>
                                        </div>
                                        <input type="file" name="arquivo" id="crm-arquivo" class="sr-only" tabindex="-1"
                                               accept="image/*,audio/*,video/mp4,video/3gpp<?= isset(crmMidiaRegras($conversaAtual['canal'])['document']) ? ',.pdf,.txt,.doc,.docx,.xls,.xlsx' : '' ?>">
                                        <input type="file" id="crm-arquivo-figurinha" class="sr-only" tabindex="-1" accept="image/*">
                                        <input type="hidden" name="tipo" id="crm-tipo-arquivo" value="auto">
                                        <textarea name="texto" id="crm-texto" rows="2" maxlength="<?= (int) $configJs['limite'] ?>"
                                                  placeholder="Escreva a mensagem" required aria-describedby="crm-dica-envio"><?= e($rascunho) ?></textarea>
                                        <button type="button" class="crm-botao-ferramenta crm-botao-microfone" id="crm-botao-microfone" title="Gravar áudio" aria-label="Gravar áudio" hidden><i class="fa-solid fa-microphone"></i></button>
                                        <button type="submit" class="btn btn-primary btn-sm crm-botao-enviar" title="Enviar (Enter)"><i class="fa-solid fa-paper-plane"></i><span class="sr-only">Enviar</span></button>
                                    </form>
                                    <div class="crm-compositor-rodape">
                                        <span id="crm-dica-envio">Enter envia · Shift+Enter quebra linha · <kbd>/</kbd> respostas rápidas · <kbd>:</kbd> emojis · arraste ou cole fotos</span>
                                        <span class="crm-contador-caracteres" id="crm-contador" hidden></span>
                                    </div>
                                    <div class="crm-ia-painel" id="crm-ia-painel" hidden aria-live="polite">
                                        <div class="crm-ia-topo">
                                            <strong><i class="fa-solid fa-wand-magic-sparkles"></i> Sugestões da IA <span class="crm-ajuda">(clique para colocar na mensagem e revisar)</span></strong>
                                            <button type="button" class="crm-link-botao" id="crm-ia-fechar">Fechar</button>
                                        </div>
                                        <div class="crm-ia-lista" id="crm-ia-lista"></div>
                                    </div>
                                <?php endif; ?>

                                <?php
                                $iaAtivaAgora = crmIaAtiva($pdo);
                                $amanha10h = crmAgoraDt()->modify('+1 day')->format('Y-m-d') . 'T10:00';
                                $amanha14h = crmAgoraDt()->modify('+1 day')->format('Y-m-d') . 'T14:00';
                                $em2Horas = crmAgoraDt()->modify('+2 hours')->format('Y-m-d\TH:i');
                                ?>
                                <div class="crm-extras-compositor">
                                    <?php if ($janelaAtual['estado'] !== 'fechada' && $iaAtivaAgora): ?>
                                        <button type="button" class="crm-extra-botao crm-extra-botao--ia" id="crm-botao-ia" title="Gera 3 sugestões de resposta com base na conversa e no cardápio">
                                            <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Sugerir com IA
                                        </button>
                                    <?php endif; ?>

                                    <?php if ($janelaAtual['estado'] !== 'fechada'): ?>
                                        <details class="crm-detalhe-extra" id="crm-detalhe-menu">
                                            <summary><i class="fa-solid fa-list-ul"></i> Menu / Botões</summary>
                                            <div class="crm-extra-painel">
                                                <form method="POST" action="crm.php" class="crm-form-inline crm-form-menu-ajax">
                                                    <input type="hidden" name="acao" value="enviar_menu">
                                                    <input type="hidden" name="modo_menu" value="padrao">
                                                    <?= crmCamposConversa($conversaAtual, $filtros) ?>
                                                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-paper-plane"></i>Enviar menu padrão (Reserva / Cardápio / Endereço / Atendente)</button>
                                                </form>
                                                <details class="crm-subdetalhe">
                                                    <summary>Montar botões avulsos nesta conversa</summary>
                                                    <form method="POST" action="crm.php" class="crm-form crm-form-menu-ajax">
                                                        <input type="hidden" name="acao" value="enviar_menu">
                                                        <input type="hidden" name="modo_menu" value="custom">
                                                        <?= crmCamposConversa($conversaAtual, $filtros) ?>
                                                        <label class="crm-campo"><span>Pergunta / texto</span>
                                                            <textarea name="texto_menu" rows="2" maxlength="1024" required placeholder="Qual unidade você prefere?"></textarea></label>
                                                        <label class="crm-campo"><span>Opções (uma por linha · até 3 viram botões diretos, 4 a 10 viram menu em lista)</span>
                                                            <textarea name="opcoes_texto" rows="3" required placeholder="Churrascaria Pampulha&#10;Casarão Itaú"></textarea></label>
                                                        <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-paper-plane"></i>Enviar opções</button>
                                                    </form>
                                                </details>
                                            </div>
                                        </details>
                                    <?php endif; ?>

                                    <details class="crm-detalhe-extra" id="crm-detalhe-agendar">
                                        <summary><i class="fa-regular fa-clock"></i> Agendar envio</summary>
                                        <form method="POST" action="crm.php" class="crm-form crm-extra-painel" id="crm-form-agendar">
                                            <input type="hidden" name="acao" value="agendar_mensagem">
                                            <?= crmCamposConversa($conversaAtual, $filtros) ?>
                                            <div class="crm-atalhos-hora">
                                                <span class="crm-ajuda">Atalhos:</span>
                                                <button type="button" class="crm-botao-mini" data-hora-agendar="<?= e($em2Horas) ?>">+2 horas</button>
                                                <button type="button" class="crm-botao-mini" data-hora-agendar="<?= e($amanha10h) ?>">Amanhã 10h</button>
                                                <button type="button" class="crm-botao-mini" data-hora-agendar="<?= e($amanha14h) ?>">Amanhã 14h</button>
                                            </div>
                                            <label class="crm-campo"><span>Enviar em (data e horário)</span>
                                                <input type="datetime-local" name="enviar_em" id="crm-agendar-em" required value="<?= e($amanha10h) ?>"></label>
                                            <label class="crm-campo"><span>Mensagem (ou deixe vazio e escolha um modelo abaixo)</span>
                                                <textarea name="texto" id="crm-agendar-texto" rows="2" maxlength="<?= (int) $configJs['limite'] ?>" placeholder="Ex.: Olá! Passando como combinamos para confirmar os detalhes do seu evento."></textarea></label>
                                            <?php if ($conversaAtual['canal'] === 'whatsapp' && $templatesAprovados !== []): ?>
                                                <details class="crm-subdetalhe">
                                                    <summary>Ou agendar um modelo aprovado (recomendado para depois das 24 h)</summary>
                                                    <?= str_replace(' required>', '>', crmCamposTemplate($templatesAprovados, 'agendar')) ?>
                                                </details>
                                            <?php endif; ?>
                                            <label class="crm-check">
                                                <input type="checkbox" name="cancelar_se_responder" value="1" checked>
                                                <span>Cancelar sozinho se o cliente escrever antes desse horário</span>
                                            </label>
                                            <button type="submit" class="btn btn-primary btn-sm"><i class="fa-regular fa-clock"></i>Agendar mensagem</button>
                                        </form>
                                    </details>

                                    <?php if ($conversaAtual['canal'] === 'whatsapp'): ?>
                                        <details class="crm-detalhe-template" id="crm-detalhe-template"<?= $janelaAtual['estado'] === 'fechada' ? ' open' : '' ?>>
                                            <summary><i class="fa-solid fa-file-lines"></i> Enviar modelo aprovado</summary>
                                            <?php if ($templatesAprovados === []): ?>
                                                <p class="crm-ajuda">Nenhum modelo aprovado sincronizado. Sincronize em <a href="crm-configuracoes.php#modelos">Ajustes do CRM</a>.</p>
                                            <?php else: ?>
                                                <form method="POST" action="crm.php" class="crm-form" id="crm-form-template">
                                                    <input type="hidden" name="acao" value="enviar_template">
                                                    <?= crmCamposConversa($conversaAtual, $filtros) ?>
                                                    <?= crmCamposTemplate($templatesAprovados, 'conversa') ?>
                                                    <p class="crm-ajuda" id="conversa-custo" hidden></p>
                                                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-paper-plane"></i>Enviar modelo</button>
                                                </form>
                                            <?php endif; ?>
                                        </details>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </main>

                <!-- Coluna 3: ficha do contato, com o cliente e as reservas -->
                <?php if ($conversaAtual !== null && !$mostrarNova): ?>
                    <aside class="crm-coluna crm-coluna-ficha" aria-label="Ficha do contato">
                        <button type="button" class="crm-voltar crm-link-botao" data-alternar-ficha><i class="fa-solid fa-arrow-left"></i> Voltar para a conversa</button>

                        <div class="crm-ficha-bloco">
                            <h4><i class="fa-solid fa-user-check"></i> Cliente</h4>
                            <?php if ($clienteAtual !== null): ?>
                                <p class="crm-ficha-nome"><strong><?= e($clienteAtual['nome']) ?></strong>
                                    <span><?= e($clienteAtual['telefone']) ?> · <?= e($clienteAtual['churrascaria'] ?? '---') ?></span></p>
                                <?php if ($aniversarioCliente !== null): ?>
                                    <div class="crm-aniversario<?= $aniversarioCliente['dias'] <= 7 ? ' crm-aniversario--perto' : '' ?>">
                                        <i class="fa-solid fa-cake-candles" aria-hidden="true"></i>
                                        <span><?= e($aniversarioCliente['data']) ?>
                                            <?= $aniversarioCliente['dias'] === 0 ? '· <strong>é hoje!</strong>' : '· ' . ($aniversarioCliente['dias'] === 1 ? 'amanhã' : 'em ' . $aniversarioCliente['dias'] . ' dias') ?>
                                            <?= $aniversarioCliente['idade'] !== null ? '· faz ' . $aniversarioCliente['idade'] . ' anos' : '' ?></span>
                                        <?php if ($parabensEnviado !== null): ?>
                                            <span class="crm-parabens-enviado"><i class="fa-solid fa-check" aria-hidden="true"></i> Parabéns <?= $parabensEnviado['status'] === 'enviado' ? 'enviado em ' . e(crmFormatarDataHora($parabensEnviado['enviado_em'])) : 'na fila' ?></span>
                                        <?php elseif ($aniversarioCliente['dias'] <= 7 && $conversaAtual['canal'] === 'whatsapp' && $templateAniversario !== null && empty($conversaAtual['descadastrado'])): ?>
                                            <form method="POST" action="crm.php" onsubmit="return confirm('Enviar o modelo de parabéns (<?= e($templateAniversario['nome']) ?>) para este cliente?')">
                                                <input type="hidden" name="acao" value="enviar_finalidade">
                                                <input type="hidden" name="finalidade" value="aniversario">
                                                <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                                <button type="submit" class="crm-botao-mini"><i class="fa-solid fa-gift"></i> Enviar parabéns</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <dl class="crm-resumo-cliente">
                                    <div><dt>Reservas</dt><dd><?= $resumoCliente['total'] ?></dd></div>
                                    <div><dt>Faltas</dt><dd><?= $resumoCliente['faltas'] ?></dd></div>
                                    <div><dt>Canceladas</dt><dd><?= $resumoCliente['canceladas'] ?></dd></div>
                                    <div class="crm-resumo-meio"><dt>Última visita</dt><dd><?= $resumoCliente['ultima_visita'] !== null ? e(date('d/m/Y', strtotime($resumoCliente['ultima_visita']))) : '---' ?></dd></div>
                                    <div class="crm-resumo-largo"><dt>Valor das que aconteceram</dt><dd><?= e(crmDinheiroTela($resumoCliente['valor'])) ?></dd></div>
                                </dl>
                            <?php else: ?>
                                <p class="crm-ajuda">Conversa sem cliente ligado<?= $conversaAtual['canal'] !== 'whatsapp' ? ' (a Meta não informa o telefone no ' . e(CRM_CANAIS[$conversaAtual['canal']]) . ')' : '' ?>. Ao criar uma reserva aqui, o cliente é cadastrado e ligado sozinho.</p>
                            <?php endif; ?>

                            <h5><i class="fa-solid fa-calendar-days"></i> Próximas reservas</h5>
                            <?php if ($resumoCliente['proximas'] === []): ?>
                                <p class="crm-ajuda">Nenhuma reserva marcada<?= crmTelefoneDaConversa($conversaAtual, $clienteAtual) === '' ? ' (sem telefone para procurar)' : '' ?>.</p>
                            <?php else: ?>
                                <ul class="crm-reservas-proximas">
                                    <?php foreach ($resumoCliente['proximas'] as $reserva): ?>
                                        <?php
                                        $confirmada = $reserva['confirmacao'] === 'Confirmado';
                                        $envioLembrete = $lembretesEnviados[crmChaveLembrete($reserva)] ?? null;
                                        ?>
                                        <li class="crm-reserva-cartao<?= $confirmada ? ' is-confirmada' : '' ?>">
                                            <div class="crm-reserva-topo">
                                                <strong><?= e(crmDataExtenso((string) $reserva['data_reserva'], true)) ?> · <?= e(crmHoraFalada((string) $reserva['hora_reserva'])) ?></strong>
                                                <?= $confirmada ? '<span class="crm-selo crm-selo--verde"><i class="fa-solid fa-circle-check"></i> Confirmada</span>' : '<span class="crm-selo crm-selo--ambar"><i class="fa-solid fa-hourglass-half"></i> A confirmar</span>' ?>
                                            </div>
                                            <div class="crm-reserva-info"><?= (int) $reserva['pessoas'] ?> pessoa(s) · <?= e($reserva['churrascaria']) ?><?= $reserva['tipo_reserva'] ? ' · ' . e($reserva['tipo_reserva']) : '' ?><?= $reserva['observacao'] ? '<br>' . e($reserva['observacao']) : '' ?></div>
                                            <?php if ($envioLembrete !== null): ?>
                                                <div class="crm-reserva-lembrete">
                                                    <i class="fa-solid fa-bell"></i>
                                                    Lembrete: <?= e(CRM_STATUS_ENVIO[$envioLembrete['status']] ?? $envioLembrete['status']) ?>
                                                    <?= $envioLembrete['enviado_em'] ? ' em ' . e(crmFormatarDataHora($envioLembrete['enviado_em'])) : '' ?>
                                                    <?= !empty($envioLembrete['mensagem_status']) && in_array($envioLembrete['mensagem_status'], ['entregue', 'lida'], true) ? ' · ' . e($envioLembrete['mensagem_status']) : '' ?>
                                                    <?= $envioLembrete['status'] === 'falhou' && $envioLembrete['erro'] ? ' · ' . e($envioLembrete['erro']) : '' ?>
                                                </div>
                                            <?php endif; ?>
                                            <div class="crm-reserva-acoes">
                                                <?php if (!$confirmada): ?>
                                                    <form method="POST" action="crm.php">
                                                        <input type="hidden" name="acao" value="reserva_confirmar">
                                                        <input type="hidden" name="reserva_id" value="<?= (int) $reserva['id'] ?>">
                                                        <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                                        <button type="submit" class="crm-botao-mini crm-botao-mini--verde" title="Marcar como confirmada no painel"><i class="fa-solid fa-check"></i> Confirmar</button>
                                                    </form>
                                                <?php endif; ?>
                                                <?php if ($conversaAtual['canal'] === 'whatsapp' && empty($conversaAtual['descadastrado']) && ($envioLembrete === null || in_array($envioLembrete['status'], ['falhou', 'ignorado'], true))): ?>
                                                    <?php if ($templateLembrete !== null): ?>
                                                        <form method="POST" action="crm.php" onsubmit="return confirm('Enviar o lembrete (modelo <?= e($templateLembrete['nome']) ?>) desta reserva?')">
                                                            <input type="hidden" name="acao" value="enviar_finalidade">
                                                            <input type="hidden" name="finalidade" value="lembrete">
                                                            <input type="hidden" name="reserva_id" value="<?= (int) $reserva['id'] ?>">
                                                            <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                                            <button type="submit" class="crm-botao-mini" title="Manda o modelo de lembrete com os botões Confirmar/Cancelar"><i class="fa-solid fa-bell"></i> Lembrete</button>
                                                        </form>
                                                    <?php else: ?>
                                                        <a class="crm-botao-mini" href="crm-configuracoes.php#automacoes" title="Escolha o modelo de lembrete nas configurações"><i class="fa-solid fa-bell"></i> Lembrete…</a>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                                <?php if ($janelaAtual['estado'] !== 'fechada' && empty($conversaAtual['descadastrado'])): ?>
                                                    <button type="button" class="crm-botao-mini" data-inserir="<?= e('Sua reserva: ' . crmTextoReserva($reserva) . '.') ?>" title="Coloca os dados da reserva na mensagem"><i class="fa-solid fa-share"></i> Na mensagem</button>
                                                <?php endif; ?>
                                                <form method="POST" action="crm.php" onsubmit="return confirm('Cancelar a reserva de <?= e(crmDataCurta((string) $reserva['data_reserva'])) ?> às <?= e(crmHoraFalada((string) $reserva['hora_reserva'])) ?>? Ela fica como Cancelada no painel.')">
                                                    <input type="hidden" name="acao" value="reserva_cancelar">
                                                    <input type="hidden" name="reserva_id" value="<?= (int) $reserva['id'] ?>">
                                                    <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                                    <button type="submit" class="crm-botao-mini crm-botao-mini--vermelho"><i class="fa-solid fa-xmark"></i> Cancelar</button>
                                                </form>
                                            </div>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>

                            <?php
                            // Formulário de nova reserva: volta preenchido depois de um erro; senão, sugestão a partir da conversa.
                            $dadosForm = $formReservaSalvo['dados'] ?? [];
                            $temSugestao = $sugestaoReserva['data'] !== null || $sugestaoReserva['hora'] !== null || $sugestaoReserva['pessoas'] !== null;
                            $valorForm = fn (string $campo, string $padrao = '') => (string) ($dadosForm[$campo] ?? $padrao);
                            $abrirForm = $formReservaSalvo !== null || ($temSugestao && $resumoCliente['proximas'] === []);
                            $estadoAviso = !empty($conversaAtual['descadastrado']) ? 'bloqueado'
                                : ($janelaAtual['estado'] !== 'fechada' ? 'texto' : ($conversaAtual['canal'] === 'whatsapp' && $templateConfirmacao !== null ? 'modelo' : 'bloqueado'));
                            ?>
                            <details class="crm-nova-reserva" id="nova-reserva-crm"<?= $abrirForm ? ' open' : '' ?>>
                                <summary><i class="fa-solid fa-calendar-plus"></i> Nova reserva<?= $temSugestao && $formReservaSalvo === null ? ' <span class="crm-selo crm-selo--sugestao">sugestão pronta</span>' : '' ?></summary>
                                <?php if ($temSugestao && $formReservaSalvo === null): ?>
                                    <p class="crm-sugestao"><i class="fa-solid fa-wand-magic-sparkles"></i> Preenchido a partir da conversa<?= $sugestaoReserva['trecho'] !== null ? ': “' . e($sugestaoReserva['trecho']) . '”' : '' ?>. Confira antes de criar.</p>
                                <?php endif; ?>
                                <form method="POST" action="crm.php" class="crm-form crm-form-reserva">
                                    <input type="hidden" name="acao" value="criar_reserva">
                                    <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                    <div class="crm-form-grade">
                                        <label class="crm-campo crm-campo--largo"><span>Nome do cliente</span>
                                            <input type="text" name="nome" maxlength="100" required value="<?= e($valorForm('nome', (string) ($clienteAtual['nome'] ?? $conversaAtual['nome_contato']))) ?>"></label>
                                        <label class="crm-campo"><span>Telefone</span>
                                            <input type="tel" name="telefone" maxlength="20" required placeholder="(31) 9XXXX-XXXX" value="<?= e($valorForm('telefone', (string) ($clienteAtual['telefone'] ?? ($conversaAtual['telefone'] ?? '')))) ?>"></label>
                                        <label class="crm-campo"><span>Churrascaria</span>
                                            <select name="churrascaria">
                                                <?php $casaPadrao = $valorForm('churrascaria', (string) ($clienteAtual['churrascaria'] ?? (nomeChurrascariaSelecionada() ?? CHURRASCARIA_PADRAO))); ?>
                                                <?php foreach (CHURRASCARIAS_RESERVA as $opcaoChurrascaria): ?>
                                                    <option value="<?= e($opcaoChurrascaria) ?>"<?= $casaPadrao === $opcaoChurrascaria ? ' selected' : '' ?>><?= e($opcaoChurrascaria) ?></option>
                                                <?php endforeach; ?>
                                            </select></label>
                                        <label class="crm-campo"><span>Data</span>
                                            <input type="date" name="data" required min="<?= e(crmHojeYmd()) ?>" value="<?= e($valorForm('data', (string) ($sugestaoReserva['data'] ?? ''))) ?>"></label>
                                        <label class="crm-campo"><span>Horário</span>
                                            <input type="time" name="hora" required value="<?= e($valorForm('hora', (string) ($sugestaoReserva['hora'] ?? ''))) ?>"></label>
                                        <label class="crm-campo"><span>Pessoas</span>
                                            <input type="number" name="pessoas" min="1" max="500" required value="<?= e($valorForm('pessoas', (string) ($sugestaoReserva['pessoas'] ?? ''))) ?>"></label>
                                        <label class="crm-campo"><span>Tipo (opcional)</span>
                                            <select name="tipo_reserva">
                                                <option value="">---</option>
                                                <?php $tipoPadrao = $valorForm('tipo_reserva', (string) ($sugestaoReserva['tipo'] ?? '')); ?>
                                                <?php foreach ($tiposReserva as $tipoOpcao): ?>
                                                    <option value="<?= e($tipoOpcao) ?>"<?= $tipoPadrao === $tipoOpcao ? ' selected' : '' ?>><?= e($tipoOpcao) ?></option>
                                                <?php endforeach; ?>
                                            </select></label>
                                        <label class="crm-campo"><span>Valor (opcional)</span>
                                            <input type="text" name="valor" inputmode="decimal" placeholder="R$ 0,00" value="<?= e($valorForm('valor')) ?>"></label>
                                        <label class="crm-campo"><span>Confirmação</span>
                                            <select name="confirmacao">
                                                <option value="Pendente"<?= $valorForm('confirmacao', 'Pendente') === 'Pendente' ? ' selected' : '' ?>>Pendente</option>
                                                <option value="Confirmado"<?= $valorForm('confirmacao') === 'Confirmado' ? ' selected' : '' ?>>Confirmado</option>
                                            </select></label>
                                        <?php if (empty($clienteAtual['data_nascimento'])): ?>
                                            <label class="crm-campo"><span>Nascimento (opcional)</span>
                                                <input type="date" name="data_nascimento" max="<?= e(crmHojeYmd()) ?>" value="<?= e($valorForm('data_nascimento')) ?>"></label>
                                        <?php endif; ?>
                                        <label class="crm-campo crm-campo--largo"><span>Observação (opcional)</span>
                                            <input type="text" name="observacao" maxlength="255" value="<?= e($valorForm('observacao')) ?>"></label>
                                    </div>
                                    <label class="crm-check<?= $estadoAviso === 'bloqueado' ? ' crm-check--desligado' : '' ?>">
                                        <input type="checkbox" name="avisar" value="1"<?= $estadoAviso !== 'bloqueado' ? ' checked' : ' disabled' ?>>
                                        <span>Avisar o cliente
                                            <?php if ($estadoAviso === 'texto'): ?>
                                                por mensagem (grátis, dentro do prazo de resposta)
                                            <?php elseif ($estadoAviso === 'modelo'): ?>
                                                com o modelo "<?= e($templateConfirmacao['nome']) ?>" (cobrado, ~<?= e(crmDinheiroTela($precoUtilidade)) ?>)
                                            <?php else: ?>
                                                <em>(não dá: <?= !empty($conversaAtual['descadastrado']) ? 'ele pediu para não receber mensagens' : 'passou o prazo e não há modelo de confirmação escolhido' ?>)</em>
                                            <?php endif; ?>
                                        </span>
                                    </label>
                                    <?php if (!empty($formReservaSalvo['duplicada'])): ?>
                                        <label class="crm-check crm-check--alerta"><input type="checkbox" name="forcar" value="1"> <span>Criar mesmo assim (o cliente já tem reserva neste dia)</span></label>
                                    <?php endif; ?>
                                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-calendar-check"></i>Criar reserva</button>
                                </form>
                            </details>

                            <?php if ($resumoCliente['anteriores'] !== []): ?>
                                <details class="crm-reservas-anteriores">
                                    <summary>Reservas anteriores (<?= count($resumoCliente['anteriores']) ?>)</summary>
                                    <ul class="crm-reservas">
                                        <?php foreach (array_slice($resumoCliente['anteriores'], 0, 8) as $reserva): ?>
                                            <?php
                                            $situacao = $reserva['status_reserva'] !== 'Reservado' ? 'Cancelada'
                                                : ($reserva['pessoas_compareceram'] === null ? 'Sem registro de presença'
                                                    : ((int) $reserva['pessoas_compareceram'] === 0 ? 'Não veio' : (int) $reserva['pessoas_compareceram'] . ' vieram'));
                                            ?>
                                            <li><strong><?= e(date('d/m/Y', strtotime($reserva['data_reserva']))) ?> <?= e(crmHoraFalada((string) $reserva['hora_reserva'])) ?></strong>
                                                · <?= (int) $reserva['pessoas'] ?> p. · <?= e($reserva['churrascaria']) ?><br><span><?= e($situacao) ?></span></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </details>
                            <?php endif; ?>

                            <p class="crm-links-ficha">
                                <?php /* Clientes e painel de reservas ficam no site (outro sistema): só com $SITE_URL no config.php. */ ?>
                                <?php if ($clienteAtual !== null && ($urlClienteSite = crmUrlSite('clientes.php?' . http_build_query(['busca' => $clienteAtual['telefone'], 'churrascaria' => 'todas']))) !== null): ?>
                                    <a href="<?= e($urlClienteSite) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-address-book"></i> Abrir em Clientes</a>
                                <?php endif; ?>
                                <?php if ($proximaReserva !== null && ($urlReservaSite = crmUrlSite('painel-reservas.php?' . http_build_query(['data' => $proximaReserva['data_reserva'], 'casas' => 'ambas']))) !== null): ?>
                                    <a href="<?= e($urlReservaSite) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-calendar-check"></i> Ver no painel</a>
                                <?php endif; ?>
                            </p>

                            <?php if ($clienteAtual !== null): ?>
                                <form method="POST" action="crm.php" onsubmit="return confirm('Desfazer o vínculo com este cliente?')">
                                    <input type="hidden" name="acao" value="desvincular_cliente">
                                    <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                    <button type="submit" class="crm-link-botao"><i class="fa-solid fa-link-slash"></i> Desfazer vínculo</button>
                                </form>
                            <?php else: ?>
                                <div class="crm-vincular" data-conversa="<?= (int) $conversaAtual['id'] ?>">
                                    <label class="crm-campo"><span>Ligar a um cliente cadastrado</span>
                                        <input type="search" id="crm-busca-cliente" placeholder="Nome ou telefone" autocomplete="off"></label>
                                    <form method="POST" action="crm.php" id="crm-form-vincular">
                                        <input type="hidden" name="acao" value="vincular_cliente">
                                        <input type="hidden" name="cliente_id" id="crm-cliente-id" value="">
                                        <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                        <ul id="crm-resultado-clientes" class="crm-resultado-clientes"></ul>
                                    </form>
                                </div>
                                <details>
                                    <summary>Cadastrar como cliente (sem reserva)</summary>
                                    <form method="POST" action="crm.php" class="crm-form">
                                        <input type="hidden" name="acao" value="cadastrar_cliente">
                                        <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                        <label class="crm-campo"><span>Nome</span><input type="text" name="nome" maxlength="100" required value="<?= e($conversaAtual['nome_contato']) ?>"></label>
                                        <label class="crm-campo"><span>Telefone</span><input type="tel" name="telefone" maxlength="20" required value="<?= e($conversaAtual['telefone'] ?? '') ?>"></label>
                                        <label class="crm-campo"><span>Churrascaria</span>
                                            <select name="churrascaria">
                                                <?php foreach (CHURRASCARIAS_RESERVA as $opcaoChurrascaria): ?>
                                                    <option value="<?= e($opcaoChurrascaria) ?>"<?= nomeChurrascariaSelecionada() === $opcaoChurrascaria ? ' selected' : '' ?>><?= e($opcaoChurrascaria) ?></option>
                                                <?php endforeach; ?>
                                            </select></label>
                                        <label class="crm-campo"><span>Data de nascimento (opcional)</span><input type="date" name="data_nascimento"></label>
                                        <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-user-plus"></i>Cadastrar e vincular</button>
                                    </form>
                                </details>
                            <?php endif; ?>
                        </div>

                        <div class="crm-ficha-bloco" id="crm-funil-ficha">
                            <h4><i class="fa-solid fa-filter-circle-dollar"></i> Eventos e orçamentos</h4>
                            <?php if ($pesquisaConversa !== null && $pesquisaConversa['respondida_em'] !== null): ?>
                                <div class="crm-pesquisa-ficha<?= !empty($pesquisaConversa['alerta']) && empty($pesquisaConversa['tratada_em']) ? ' is-alerta' : '' ?>">
                                    <strong><i class="fa-solid fa-star" aria-hidden="true"></i> Pesquisa: <?= e((string) $pesquisaConversa['resposta']) ?> (<?= (int) $pesquisaConversa['nota'] ?>/5)</strong>
                                    <?php if (!empty($pesquisaConversa['comentario'])): ?>
                                        <span>“<?= e($pesquisaConversa['comentario']) ?>”</span>
                                    <?php endif; ?>
                                    <a href="crm-envios.php?aba=pesquisa">Ver em Pesquisas</a>
                                </div>
                            <?php endif; ?>
                            <?php if ($oportunidadesConversa === []): ?>
                                <p class="crm-ajuda">Orçamento de aniversário, confraternização ou casamento? Coloque no <a href="crm-funil.php">funil de eventos</a> para acompanhar com lembrete de retorno.</p>
                            <?php else: ?>
                                <ul class="crm-reservas-proximas">
                                    <?php foreach ($oportunidadesConversa as $op): ?>
                                        <?php $etapaAberta = in_array($op['etapa'], CRM_FUNIL_ETAPAS_ABERTAS, true); ?>
                                        <li class="crm-reserva-cartao<?= $op['etapa'] === 'fechado' ? ' is-confirmada' : '' ?>">
                                            <div class="crm-reserva-topo">
                                                <strong><?= e(CRM_FUNIL_TIPOS[$op['tipo']] ?? 'Evento') ?><?= (float) $op['valor'] > 0 ? ' · ' . e(crmDinheiroTela((float) $op['valor'])) : '' ?></strong>
                                                <span class="crm-selo <?= $op['etapa'] === 'fechado' ? 'crm-selo--verde' : ($op['etapa'] === 'perdido' ? 'crm-selo--vermelho' : 'crm-selo--azul') ?>"><?= e(CRM_FUNIL_ETAPAS[$op['etapa']] ?? $op['etapa']) ?></span>
                                            </div>
                                            <div class="crm-reserva-info">
                                                <?= !empty($op['data_evento']) ? 'Evento: ' . e(crmDataCurta((string) $op['data_evento'])) : '' ?>
                                                <?= !empty($op['pessoas']) ? ' · ' . (int) $op['pessoas'] . ' p.' : '' ?>
                                                <?= !empty($op['churrascaria']) ? ' · ' . e($op['churrascaria']) : '' ?>
                                                <?php if (!empty($op['retorno_em']) && $etapaAberta): ?>
                                                    <br><strong><i class="fa-solid fa-bell" aria-hidden="true"></i> Retorno <?= e(crmDataCurta((string) $op['retorno_em'])) ?></strong><?= $op['retorno_nota'] ? ': ' . e($op['retorno_nota']) : '' ?>
                                                <?php endif; ?>
                                            </div>
                                            <div class="crm-reserva-acoes">
                                                <?php if (!empty($op['retorno_em']) && $etapaAberta): ?>
                                                    <form method="POST" action="crm.php">
                                                        <input type="hidden" name="acao" value="funil_retorno_feito">
                                                        <input type="hidden" name="oportunidade_id" value="<?= (int) $op['id'] ?>">
                                                        <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                                        <button type="submit" class="crm-botao-mini crm-botao-mini--verde"><i class="fa-solid fa-check"></i> Retorno feito</button>
                                                    </form>
                                                <?php endif; ?>
                                                <a class="crm-botao-mini" href="crm-funil.php?editar=<?= (int) $op['id'] ?>"><i class="fa-solid fa-pen"></i> Abrir no funil</a>
                                            </div>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <details class="crm-venda-detalhe">
                                <summary><i class="fa-solid fa-plus"></i> Novo orçamento no funil</summary>
                                <form method="POST" action="crm.php" class="crm-form crm-form-venda">
                                    <input type="hidden" name="acao" value="funil_criar">
                                    <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                    <label class="crm-venda-campo"><span>Nome / Empresa</span>
                                        <input type="text" name="nome" maxlength="100" required value="<?= e((string) ($clienteAtual['nome'] ?? $conversaAtual['nome_contato'])) ?>"></label>
                                    <input type="hidden" name="telefone" value="<?= e((string) ($clienteAtual['telefone'] ?? ($conversaAtual['telefone'] ?? ''))) ?>">
                                    <div class="crm-venda-duplo">
                                        <label class="crm-venda-campo"><span>Tipo</span>
                                            <select name="tipo_evento">
                                                <?php foreach (CRM_FUNIL_TIPOS as $chaveTipoOp => $rotuloTipoOp): ?>
                                                    <option value="<?= e($chaveTipoOp) ?>"><?= e($rotuloTipoOp) ?></option>
                                                <?php endforeach; ?>
                                            </select></label>
                                        <label class="crm-venda-campo"><span>Etapa</span>
                                            <select name="etapa">
                                                <?php foreach (CRM_FUNIL_ETAPAS_ABERTAS as $etAb): ?>
                                                    <option value="<?= e($etAb) ?>"><?= e(CRM_FUNIL_ETAPAS[$etAb]) ?></option>
                                                <?php endforeach; ?>
                                            </select></label>
                                    </div>
                                    <div class="crm-venda-duplo">
                                        <label class="crm-venda-campo"><span>Valor (R$)</span><input type="text" name="valor" inputmode="decimal" placeholder="0,00" maxlength="15"></label>
                                        <label class="crm-venda-campo"><span>Pessoas</span><input type="number" name="pessoas" min="0" max="5000" placeholder="ex.: 40"></label>
                                    </div>
                                    <div class="crm-venda-duplo">
                                        <label class="crm-venda-campo"><span>Data do evento</span><input type="date" name="data_evento"></label>
                                        <label class="crm-venda-campo"><span>Retornar em</span><input type="date" name="retorno_em"></label>
                                    </div>
                                    <label class="crm-venda-campo"><span>Lembrete de retorno</span>
                                        <input type="text" name="retorno_nota" maxlength="200" placeholder="Ex.: ligar de volta dia 10"></label>
                                    <label class="crm-venda-campo"><span>Casa</span>
                                        <select name="churrascaria">
                                            <option value="">A definir</option>
                                            <?php foreach (CHURRASCARIAS_RESERVA as $casaOpcao): ?>
                                                <option value="<?= e($casaOpcao) ?>"<?= ($clienteAtual['churrascaria'] ?? $casaCrm) === $casaOpcao ? ' selected' : '' ?>><?= e($casaOpcao) ?></option>
                                            <?php endforeach; ?>
                                        </select></label>
                                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-filter-circle-dollar"></i>Criar orçamento</button>
                                </form>
                            </details>
                        </div>

                        <div class="crm-ficha-bloco" id="crm-resultado">
                            <h4><i class="fa-solid fa-sack-dollar"></i> Resultado da conversa</h4>
                            <?php if ($vendasConversa === []): ?>
                                <p class="crm-ajuda">Fechou um evento, orçamento ou outra venda? Registre aqui para entrar nos <a href="crm-relatorios.php">relatórios</a>. A reserva criada por esta conversa já conta sozinha.</p>
                            <?php else: ?>
                                <ul class="crm-vendas-lista">
                                    <?php foreach ($vendasConversa as $venda): ?>
                                        <?php $perdida = $venda['resultado'] === 'perdida'; ?>
                                        <li class="crm-venda<?= $perdida ? ' crm-venda--perdida' : '' ?><?= $venda['cancelada'] ? ' crm-venda--cancelada' : '' ?>">
                                            <div class="crm-venda-info">
                                                <strong>
                                                    <?php if ($perdida): ?>
                                                        <span class="crm-selo crm-selo--vermelho">Perdida</span> <?= e(CRM_MOTIVOS_PERDA[$venda['motivo']] ?? 'Outro motivo') ?>
                                                    <?php else: ?>
                                                        <span class="crm-selo crm-selo--<?= $venda['cancelada'] ? 'cinza' : 'verde' ?>"><?= $venda['cancelada'] ? 'Reserva cancelada' : 'Venda' ?></span>
                                                        <?= e(CRM_TIPOS_VENDA[$venda['tipo']] ?? 'Outra venda') ?><?= $venda['valor_final'] > 0 ? ' · ' . e(crmDinheiroTela($venda['valor_final'])) : '' ?>
                                                    <?php endif; ?>
                                                </strong>
                                                <span><?= $venda['descricao'] ? e($venda['descricao']) . ' · ' : '' ?><?= $venda['pessoas'] ? (int) $venda['pessoas'] . ' pessoa(s) · ' : '' ?><?= e(crmFormatarDataHora($venda['criado_em'], true)) ?> · <?= e($venda['funcionario_nome'] ?: '---') ?><?= $venda['automatica'] ? ' · automática' : '' ?></span>
                                            </div>
                                            <form method="POST" action="crm.php" onsubmit="return confirm('Apagar este resultado? Ele sai dos relatórios.')">
                                                <input type="hidden" name="acao" value="excluir_venda">
                                                <input type="hidden" name="venda_id" value="<?= (int) $venda['id'] ?>">
                                                <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                                <button type="submit" class="crm-venda-apagar" title="Apagar este resultado" aria-label="Apagar este resultado"><i class="fa-solid fa-trash-can"></i></button>
                                            </form>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <details class="crm-venda-detalhe">
                                <summary><i class="fa-solid fa-circle-check"></i> Registrar venda fechada</summary>
                                <form method="POST" action="crm.php" class="crm-form crm-form-venda">
                                    <input type="hidden" name="acao" value="registrar_venda">
                                    <input type="hidden" name="resultado" value="ganha">
                                    <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                    <label class="crm-venda-campo"><span>O que foi vendido</span>
                                        <select name="tipo">
                                            <?php foreach (CRM_TIPOS_VENDA as $chaveTipo => $rotuloTipo): ?>
                                                <option value="<?= e($chaveTipo) ?>"<?= $chaveTipo === 'evento' ? ' selected' : '' ?>><?= e($rotuloTipo) ?></option>
                                            <?php endforeach; ?>
                                        </select></label>
                                    <div class="crm-venda-duplo">
                                        <label class="crm-venda-campo"><span>Valor (R$)</span><input type="text" name="valor" inputmode="decimal" placeholder="0,00" maxlength="15"></label>
                                        <label class="crm-venda-campo"><span>Pessoas</span><input type="number" name="pessoas" min="0" max="5000" placeholder="opcional"></label>
                                    </div>
                                    <label class="crm-venda-campo"><span>Casa</span>
                                        <select name="churrascaria">
                                            <option value="">Não informar</option>
                                            <?php foreach (CHURRASCARIAS_RESERVA as $casaOpcao): ?>
                                                <option value="<?= e($casaOpcao) ?>"<?= $casaCrm === $casaOpcao ? ' selected' : '' ?>><?= e($casaOpcao) ?></option>
                                            <?php endforeach; ?>
                                        </select></label>
                                    <label class="crm-venda-campo"><span>Descrição</span><input type="text" name="descricao" maxlength="200" placeholder="Ex.: confraternização da empresa, 15/12"></label>
                                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-circle-check"></i> Registrar venda</button>
                                </form>
                            </details>
                            <details class="crm-venda-detalhe">
                                <summary><i class="fa-solid fa-circle-xmark"></i> Marcar como perdida</summary>
                                <form method="POST" action="crm.php" class="crm-form crm-form-venda">
                                    <input type="hidden" name="acao" value="registrar_venda">
                                    <input type="hidden" name="resultado" value="perdida">
                                    <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                    <label class="crm-venda-campo"><span>Motivo</span>
                                        <select name="motivo" required>
                                            <option value="">Escolha</option>
                                            <?php foreach (CRM_MOTIVOS_PERDA as $chaveMotivo => $rotuloMotivo): ?>
                                                <option value="<?= e($chaveMotivo) ?>"><?= e($rotuloMotivo) ?></option>
                                            <?php endforeach; ?>
                                        </select></label>
                                    <label class="crm-venda-campo"><span>Observação</span><input type="text" name="descricao" maxlength="200" placeholder="opcional"></label>
                                    <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-circle-xmark"></i> Registrar perda</button>
                                </form>
                            </details>
                        </div>

                        <div class="crm-ficha-bloco">
                            <h4><i class="fa-solid fa-tags"></i> Etiquetas</h4>
                            <?php if ($todasEtiquetas === []): ?>
                                <p class="crm-ajuda">Crie etiquetas em <a href="crm-configuracoes.php#etiquetas">Ajustes do CRM</a> (ex.: Evento, Orçamento, Reclamação).</p>
                            <?php else: ?>
                                <form method="POST" action="crm.php" class="crm-form crm-etiquetas-form" id="crm-form-etiquetas">
                                    <input type="hidden" name="acao" value="etiquetas">
                                    <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                    <div class="crm-etiquetas-opcoes">
                                        <?php foreach ($todasEtiquetas as $etiqueta): ?>
                                            <?php $marcada = in_array((int) $etiqueta['id'], $etiquetasConversa, true); ?>
                                            <label class="crm-etiqueta-opcao<?= $marcada ? ' is-marcada' : '' ?>" style="--etiqueta-cor: <?= e(preg_match('/^#[0-9a-fA-F]{6}$/', (string) $etiqueta['cor']) ? $etiqueta['cor'] : '#8b2e2e') ?>">
                                                <input type="checkbox" name="etiquetas[]" value="<?= (int) $etiqueta['id'] ?>" data-etiqueta="<?= (int) $etiqueta['id'] ?>"<?= $marcada ? ' checked' : '' ?>>
                                                <?= e($etiqueta['nome']) ?>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                    <button type="submit" class="btn btn-outline btn-sm crm-sem-js">Salvar etiquetas</button>
                                </form>
                            <?php endif; ?>
                        </div>

                        <div class="crm-ficha-bloco">
                            <h4><i class="fa-solid fa-note-sticky"></i> Nota interna</h4>
                            <form method="POST" action="crm.php" class="crm-form" id="crm-form-nota">
                                <input type="hidden" name="acao" value="nota">
                                <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                <textarea name="texto" rows="3" maxlength="2000" placeholder="Só a equipe vê. Nada é enviado ao contato." required></textarea>
                                <button type="submit" class="btn btn-outline btn-sm">Adicionar nota</button>
                            </form>
                        </div>

                        <div class="crm-ficha-bloco">
                            <h4><i class="fa-solid fa-id-card"></i> Contato</h4>
                            <dl class="crm-dados">
                                <dt>Nome no <?= e(CRM_CANAIS[$conversaAtual['canal']]) ?></dt><dd><?= e($conversaAtual['nome_contato'] !== '' ? $conversaAtual['nome_contato'] : '---') ?></dd>
                                <?php if ($conversaAtual['canal'] === 'whatsapp'): ?>
                                    <dt>Telefone</dt><dd><?= e($conversaAtual['telefone'] ?: '---') ?></dd>
                                <?php else: ?>
                                    <dt>Usuário</dt><dd><?= $conversaAtual['usuario_social'] ? '@' . e($conversaAtual['usuario_social']) : '---' ?></dd>
                                <?php endif; ?>
                                <dt>Primeiro contato</dt><dd><?= e(crmFormatarDataHora($conversaAtual['criado_em'])) ?></dd>
                                <dt>Última mensagem do contato</dt><dd><?= e(crmFormatarDataHora($conversaAtual['ultima_msg_cliente_em'])) ?></dd>
                            </dl>
                            <details>
                                <summary>Renomear contato</summary>
                                <form method="POST" action="crm.php" class="crm-form crm-form--linha">
                                    <input type="hidden" name="acao" value="renomear">
                                    <?= crmCamposConversa($conversaAtual, $filtros, true) ?>
                                    <input type="text" name="nome" value="<?= e($conversaAtual['nome_contato']) ?>" maxlength="200" aria-label="Nome do contato">
                                    <button type="submit" class="btn btn-outline btn-sm">Salvar</button>
                                </form>
                            </details>
                        </div>
                    </aside>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <div class="crm-toasts" id="crm-toasts" aria-live="polite"></div>

    <script>window.CrmConfig = <?= json_encode($configJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <script src="crm.js?v=20261201-7"></script>
    <script src="crm-midia.js?v=20261201-4"></script>
    <script src="crm-emojis.js?v=20261201-1"></script>
    <?php renderizarControleSessao(); ?>
</body>
</html>
