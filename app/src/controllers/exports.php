<?php
declare(strict_types=1);

/** Arquivos de planilha disponíveis para cada ótica. Todas as consultas usam company_id. */
function exportDefinitions(): array
{
    return [
        'clients' => [
            'name' => 'clientes', 'from' => 'clients c', 'alias' => 'c', 'date' => 'c.created_at',
            'fields' => [
                'id' => ['Código interno', 'c.id'], 'kind' => ['Tipo', 'c.kind'], 'name' => ['Nome', 'c.name'],
                'nickname' => ['Apelido', 'c.nickname'], 'cpf' => ['CPF', 'c.cpf'], 'rg' => ['RG', 'c.rg'],
                'birth_date' => ['Nascimento', 'c.birth_date'], 'gender' => ['Sexo', 'c.gender'],
                'phone' => ['Telefone', 'c.phone'], 'whatsapp' => ['WhatsApp', 'c.whatsapp'], 'email' => ['E-mail', 'c.email'],
                'zip' => ['CEP', 'c.zip'], 'address' => ['Endereço', 'c.address'], 'number' => ['Número', 'c.number'],
                'complement' => ['Complemento', 'c.complement'], 'neighborhood' => ['Bairro', 'c.neighborhood'],
                'city' => ['Cidade', 'c.city'], 'state' => ['UF', 'c.state'], 'origin' => ['Origem', 'c.origin'],
                'notes' => ['Observações', 'c.notes'], 'message_consent' => ['Aceita mensagens', 'c.message_consent'],
                'created_at' => ['Cadastrado em', 'c.created_at'], 'deleted_at' => ['Excluído em', 'c.deleted_at'],
            ],
        ],
        'products' => [
            'name' => 'produtos', 'from' => 'products p', 'alias' => 'p', 'date' => 'p.created_at',
            'fields' => [
                'id' => ['Código interno', 'p.id'], 'sku' => ['Referência', 'p.sku'], 'barcode' => ['Código de barras', 'p.barcode'],
                'name' => ['Produto', 'p.name'], 'category' => ['Categoria', 'p.category'], 'brand' => ['Marca', 'p.brand'],
                'model' => ['Modelo', 'p.model'], 'color' => ['Cor', 'p.color'], 'size' => ['Tamanho', 'p.size'],
                'unit' => ['Unidade', 'p.unit'], 'cost' => ['Custo', 'p.cost'], 'price' => ['Preço', 'p.price'],
                'stock' => ['Estoque', 'p.stock'], 'min_stock' => ['Estoque mínimo', 'p.min_stock'],
                'supplier' => ['Fornecedor', 'f.name'], 'active' => ['Ativo', 'p.active'],
                'created_at' => ['Cadastrado em', 'p.created_at'],
            ],
            'join' => 'LEFT JOIN partners f ON f.id = p.supplier_id AND f.company_id = p.company_id',
        ],
        'partners' => [
            'name' => 'fornecedores', 'from' => 'partners p', 'alias' => 'p', 'date' => 'p.id',
            'fields' => [
                'id' => ['Código interno', 'p.id'], 'type' => ['Tipo', 'p.type'], 'name' => ['Nome', 'p.name'],
                'trade_name' => ['Nome fantasia', 'p.trade_name'], 'document' => ['Documento', 'p.document'],
                'contact_name' => ['Contato', 'p.contact_name'], 'phone' => ['Telefone', 'p.phone'],
                'whatsapp' => ['WhatsApp', 'p.whatsapp'], 'email' => ['E-mail', 'p.email'],
                'address' => ['Endereço', 'p.address'], 'city' => ['Cidade', 'p.city'], 'state' => ['UF', 'p.state'],
            ],
        ],
        'sales' => [
            'name' => 'vendas', 'from' => 'sales s', 'alias' => 's', 'date' => 's.sale_date',
            'fields' => [
                'id' => ['Código interno', 's.id'], 'number' => ['Número', 's.number'], 'sale_date' => ['Data', 's.sale_date'],
                'client' => ['Cliente', 'c.name'], 'client_cpf' => ['CPF do cliente', 'c.cpf'],
                'seller' => ['Vendedor', 'u.name'], 'status' => ['Situação', 's.status'],
                'delivery_date' => ['Entrega', 's.delivery_date'], 'subtotal' => ['Subtotal', 's.subtotal'],
                'discount' => ['Desconto', 's.discount'], 'total' => ['Total', 's.total'], 'paid' => ['Pago', 's.paid'],
                'payment_terms' => ['Condições de pagamento', 's.payment_terms'], 'notes' => ['Observações', 's.notes'],
            ],
            'join' => 'LEFT JOIN clients c ON c.id = s.client_id AND c.company_id = s.company_id '
                . 'LEFT JOIN users u ON u.id = s.seller_id',
        ],
        'sale_items' => [
            'name' => 'itens-vendas', 'from' => 'sale_items i', 'alias' => 'i', 'date' => 's.sale_date',
            'fields' => [
                'id' => ['Código interno', 'i.id'], 'sale_number' => ['Número da venda', 's.number'],
                'sale_date' => ['Data da venda', 's.sale_date'], 'product_sku' => ['Referência do produto', 'p.sku'],
                'description' => ['Descrição', 'i.description'], 'quantity' => ['Quantidade', 'i.quantity'],
                'unit_price' => ['Preço unitário', 'i.unit_price'], 'discount' => ['Desconto', 'i.discount'],
                'total' => ['Total', 'i.total'],
            ],
            'join' => 'JOIN sales s ON s.id = i.sale_id AND s.company_id = i.company_id '
                . 'LEFT JOIN products p ON p.id = i.product_id AND p.company_id = i.company_id',
        ],
        'payments' => [
            'name' => 'parcelas', 'from' => 'sale_payments p', 'alias' => 'p', 'date' => 's.sale_date',
            'fields' => [
                'id' => ['Código interno', 'p.id'], 'sale_number' => ['Número da venda', 's.number'],
                'sale_date' => ['Data da venda', 's.sale_date'], 'client' => ['Cliente', 'c.name'],
                'method' => ['Forma de pagamento', 'p.method'], 'installment' => ['Parcela', 'p.installment'],
                'amount' => ['Valor', 'p.amount'], 'due_date' => ['Vencimento', 'p.due_date'],
                'paid_at' => ['Pago em', 'p.paid_at'], 'notes' => ['Observações', 'p.notes'],
            ],
            'join' => 'JOIN sales s ON s.id = p.sale_id AND s.company_id = p.company_id '
                . 'LEFT JOIN clients c ON c.id = s.client_id AND c.company_id = p.company_id',
        ],
        'prescriptions' => [
            'name' => 'receitas', 'from' => 'prescriptions r', 'alias' => 'r', 'date' => 'r.created_at',
            'fields' => [
                'id' => ['Código interno', 'r.id'], 'client' => ['Cliente', 'c.name'], 'client_cpf' => ['CPF do cliente', 'c.cpf'],
                'prescribed_at' => ['Data da receita', 'r.prescribed_at'], 'expires_at' => ['Validade', 'r.expires_at'],
                'doctor' => ['Médico', 'r.doctor'], 'doctor_crm' => ['CRM', 'r.doctor_crm'],
                'od_sph' => ['OD esférico', 'r.od_sph'], 'od_cyl' => ['OD cilíndrico', 'r.od_cyl'],
                'od_axis' => ['OD eixo', 'r.od_axis'], 'od_dnp' => ['OD DNP', 'r.od_dnp'],
                'od_height' => ['OD altura', 'r.od_height'], 'oe_sph' => ['OE esférico', 'r.oe_sph'],
                'oe_cyl' => ['OE cilíndrico', 'r.oe_cyl'], 'oe_axis' => ['OE eixo', 'r.oe_axis'],
                'oe_dnp' => ['OE DNP', 'r.oe_dnp'], 'oe_height' => ['OE altura', 'r.oe_height'],
                'addition' => ['Adição', 'r.addition'], 'notes' => ['Observações', 'r.notes'],
            ],
            'join' => 'JOIN clients c ON c.id = r.client_id AND c.company_id = r.company_id',
        ],
        'service_orders' => [
            'name' => 'ordens-servico', 'from' => 'service_orders o', 'alias' => 'o', 'date' => 'o.created_at',
            'fields' => [
                'id' => ['Código interno', 'o.id'], 'number' => ['Número', 'o.number'],
                'client' => ['Cliente', 'c.name'], 'sale_number' => ['Número da venda', 's.number'],
                'laboratory' => ['Laboratório', 'p.name'], 'status' => ['Etapa', 'o.status'],
                'lens_description' => ['Lentes', 'o.lens_description'], 'frame_description' => ['Armação', 'o.frame_description'],
                'promised_date' => ['Previsão', 'o.promised_date'], 'delivered_at' => ['Entregue em', 'o.delivered_at'],
                'lab_cost' => ['Custo laboratório', 'o.lab_cost'], 'notes' => ['Observações', 'o.notes'],
                'created_at' => ['Criada em', 'o.created_at'],
            ],
            'join' => 'LEFT JOIN clients c ON c.id = o.client_id AND c.company_id = o.company_id '
                . 'LEFT JOIN sales s ON s.id = o.sale_id AND s.company_id = o.company_id '
                . 'LEFT JOIN partners p ON p.id = o.laboratory_id AND p.company_id = o.company_id',
        ],
    ];
}

/** Neutraliza valores interpretados como fórmulas por aplicativos de planilha. */
function safeCsvValue(mixed $value): string
{
    $text = (string) ($value ?? '');
    if (!is_numeric($text) && preg_match('/^\s*[=+\-@]/u', $text)) {
        return "'" . $text;
    }
    return $text;
}

function handleExports(string $method, array $input): never
{
    requirePermission('manage');
    if ($method !== 'POST') {
        sendError('Método não permitido.', 405);
    }

    $definitions = exportDefinitions();
    $entity = enumValue($input, 'entity', array_keys($definitions));
    $definition = $definitions[$entity];
    $from = optionalDate($input, 'date_from');
    $to = optionalDate($input, 'date_to');
    if (($from || $to) && $entity === 'partners') {
        sendError('O período não se aplica a fornecedores.');
    }
    if ($from && $to && $from > $to) {
        sendError('A data inicial deve ser anterior à data final.');
    }

    $alias = $definition['alias'];
    $fields = $definition['fields'];
    $select = implode(', ', array_map(
        static fn(string $key, array $field): string => $field[1] . ' AS `' . $key . '`',
        array_keys($fields),
        array_values($fields),
    ));
    $where = ["{$alias}.company_id = ?", "{$alias}.id > ?"];
    $dateParams = [];
    if ($from) {
        $where[] = $definition['date'] . ' >= ?';
        $dateParams[] = $from;
    }
    if ($to) {
        $where[] = $definition['date'] . ' < DATE_ADD(?, INTERVAL 1 DAY)';
        $dateParams[] = $to;
    }
    $sql = "SELECT {$alias}.id AS _cursor, {$select} FROM {$definition['from']} "
        . ($definition['join'] ?? '') . ' WHERE ' . implode(' AND ', $where)
        . " ORDER BY {$alias}.id LIMIT 1000";
    $companyId = Context::companyId();
    $cursor = 0;
    // Executa a primeira consulta antes dos cabeçalhos, permitindo retornar erros em JSON.
    $rows = fetchAllRows($sql, [$companyId, $cursor, ...$dateParams]);
    auditLog('export', $entity, null, 'Dados exportados: ' . $definition['name']);

    header_remove('Content-Type');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="ocular-' . $definition['name'] . '-' . date('Ymd-His') . '.csv"');
    header('Cache-Control: no-store');
    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, array_column($fields, 0), ';', '"', '');
    while ($rows) {
        foreach ($rows as $row) {
            $cursor = (int) $row['_cursor'];
            $values = array_map(static fn(string $key): string => safeCsvValue($row[$key] ?? null), array_keys($fields));
            fputcsv($output, $values, ';', '"', '');
        }
        $rows = fetchAllRows($sql, [$companyId, $cursor, ...$dateParams]);
    }
    fclose($output);
    exit();
}
