<?php
// Mais de uma conta por canal: até CRM_CONTAS_MAX números de WhatsApp, Páginas do Facebook (Messenger)
// e perfis do Instagram. A conta 1 vem das variáveis de sempre do config.php (WA_PHONE_NUMBER_ID,
// META_PAGE_ID, META_IG_ID...); a conta 2 das mesmas com "_2" no fim (WA_PHONE_NUMBER_ID_2...).
//
// Cada conversa guarda em crm_conversas.conta qual conta recebeu o contato: vazio = conta 1 (assim as
// conversas de antes continuam na conta principal), senão o id da conta na Meta (phone_number_id,
// id da Página ou id do Instagram). Responder usa sempre a mesma conta da conversa: crmUsarConta()
// troca os campos wa_* / page_* / ig_id que crmConfig() devolve, e as funções de lib/MetaApi.php
// passam a falar com aquela conta.

const CRM_CONTAS_MAX = 2;

/** Campo do id de cada canal dentro de um conjunto de contas. */
function crmCampoIdConta(string $canal): string
{
    return $canal === 'whatsapp' ? 'wa_phone_number_id' : ($canal === 'messenger' ? 'page_id' : 'ig_id');
}

/**
 * Os conjuntos de contas do config.php, por número (1, 2...). Cada um tem os campos wa_*, page_*, ig_id
 * e os nomes que aparecem no CRM. Na conta 2, o token e a conta do WhatsApp Business podem ficar vazios
 * quando são os mesmos da conta 1 (dois números do mesmo negócio).
 */
function crmLerContas(callable $texto): array
{
    $contas = [];
    for ($i = 1; $i <= CRM_CONTAS_MAX; $i++) {
        $sufixo = $i === 1 ? '' : '_' . $i;
        $conta = [
            'wa_phone_number_id' => $texto('WA_PHONE_NUMBER_ID' . $sufixo),
            'wa_waba_id' => $texto('WA_WABA_ID' . $sufixo),
            'wa_token' => $texto('WA_ACCESS_TOKEN' . $sufixo),
            'page_id' => $texto('META_PAGE_ID' . $sufixo),
            'page_token' => $texto('META_PAGE_TOKEN' . $sufixo),
            'ig_id' => $texto('META_IG_ID' . $sufixo),
            'nome_whatsapp' => mb_substr($texto('WA_NOME' . $sufixo), 0, 40),
            'nome_messenger' => mb_substr($texto('META_PAGE_NOME' . $sufixo), 0, 40),
            'nome_instagram' => mb_substr($texto('META_IG_NOME' . $sufixo), 0, 40),
        ];
        if ($i > 1) {
            $conta['wa_waba_id'] = $conta['wa_waba_id'] !== '' ? $conta['wa_waba_id'] : $contas[1]['wa_waba_id'];
            $conta['wa_token'] = $conta['wa_token'] !== '' ? $conta['wa_token'] : $contas[1]['wa_token'];
        }
        $contas[$i] = $conta;
    }

    return $contas;
}

/** A conta em uso nas chamadas à Meta (1 = principal). Com $definir, troca. */
function crmContaAtiva(?int $definir = null): int
{
    static $ativa = 1;
    if ($definir !== null) {
        $ativa = $definir;
    }

    return $ativa;
}

/** Número da conta (1, 2...) a partir do valor gravado na conversa; conta que saiu do config.php vale a 1. */
function crmIndiceConta(string $canal, ?string $conta): int
{
    $conta = (string) $conta;
    if ($conta === '') {
        return 1;
    }
    $campo = crmCampoIdConta($canal);
    foreach (crmConfigBase()['contas'] as $indice => $dados) {
        if ($indice > 1 && $dados[$campo] === $conta) {
            return $indice;
        }
    }

    return 1;
}

/** Passa a falar com a conta da conversa (antes de qualquer envio, download ou consulta à Meta). */
function crmUsarConta(string $canal, ?string $conta): void
{
    crmContaAtiva(crmIndiceConta($canal, $conta));
}

function crmUsarContaDaConversa(array $conversa): void
{
    crmUsarConta((string) ($conversa['canal'] ?? ''), (string) ($conversa['conta'] ?? ''));
}

/**
 * As contas de um canal que estão no config.php: a 1 sempre (mesmo vazia, é o modo de teste), as outras
 * só com o id preenchido. Cada item: indice, conta (o valor gravado na conversa), id e nome.
 */
function crmContasDoCanal(string $canal): array
{
    $campo = crmCampoIdConta($canal);
    $lista = [];
    foreach (crmConfigBase()['contas'] as $indice => $dados) {
        if ($indice > 1 && $dados[$campo] === '') {
            continue;
        }
        $nome = $dados['nome_' . $canal];
        $lista[] = [
            'indice' => $indice,
            'conta' => $indice === 1 ? '' : $dados[$campo],
            'id' => $dados[$campo],
            'nome' => $nome !== '' ? $nome : (CRM_CANAIS[$canal] ?? $canal) . ' ' . $indice,
        ];
    }

    return $lista;
}

function crmTemVariasContas(?string $canal = null): bool
{
    foreach ($canal !== null ? [$canal] : array_keys(CRM_CANAIS) as $umCanal) {
        if (count(crmContasDoCanal($umCanal)) > 1) {
            return true;
        }
    }

    return false;
}

/** Nome da conta da conversa ("WhatsApp 2", ou o nome do config.php). Vazio se o canal tem uma conta só. */
function crmNomeConta(string $canal, ?string $conta): string
{
    $contas = crmContasDoCanal($canal);
    if (count($contas) < 2) {
        return '';
    }
    $indice = crmIndiceConta($canal, $conta);
    foreach ($contas as $item) {
        if ($item['indice'] === $indice) {
            return $item['nome'];
        }
    }

    return '';
}

/**
 * Quem recebeu um evento do webhook. Devolve o valor a gravar na conversa ('' = conta 1) ou null quando
 * o id não é de nenhuma conta do config.php (outro número ou Página do mesmo app: fica de fora).
 * Sem a conta 1 preenchida (modo de teste), tudo que não é de outra conta vale como conta 1.
 */
function crmContaRecebida(string $canal, string $idRecebido): ?string
{
    if ($idRecebido === '') {
        return null;
    }
    $campo = crmCampoIdConta($canal);
    $contas = crmConfigBase()['contas'];
    foreach ($contas as $indice => $dados) {
        if ($indice > 1 && $dados[$campo] !== '' && $dados[$campo] === $idRecebido) {
            return $idRecebido;
        }
    }
    if ($contas[1][$campo] === '' || $contas[1][$campo] === $idRecebido) {
        return '';
    }

    return null;
}

/** O id que a Meta usaria ao mandar eventos desta conta (usado pelos simuladores do modo de teste). */
function crmIdRecebimento(string $canal, ?string $conta): string
{
    $conta = (string) $conta;
    if ($conta !== '') {
        return $conta;
    }
    $id = crmConfigBase()['contas'][1][crmCampoIdConta($canal)];
    if ($id !== '') {
        return $id;
    }

    return $canal === 'whatsapp' ? 'simulado' : ($canal === 'messenger' ? '1000000000' : '1000000001');
}

/** Opções "Conta" para os formulários (vazio quando o canal tem uma conta só). */
function crmOpcoesContas(string $canal, ?string $selecionada = null): string
{
    $contas = crmContasDoCanal($canal);
    if (count($contas) < 2) {
        return '';
    }
    $html = '';
    foreach ($contas as $item) {
        $html .= '<option value="' . e($item['conta']) . '"' . ((string) $selecionada === $item['conta'] ? ' selected' : '') . '>'
            . e($item['nome']) . '</option>';
    }

    return $html;
}
