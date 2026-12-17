import { useState } from 'react';
import { Download } from 'lucide-react';
import { downloadPost } from '../lib/api.js';
import { useSession } from '../lib/session.jsx';
import { Button, Card, Empty, Field, Input, PageHeader, Select, useToast } from '../components/ui.jsx';

const DATASETS = [
  { value: 'clients', label: 'Clientes', date: 'cadastro' },
  { value: 'products', label: 'Produtos e estoque', date: 'cadastro' },
  { value: 'partners', label: 'Fornecedores e laboratórios' },
  { value: 'sales', label: 'Vendas', date: 'venda' },
  { value: 'sale_items', label: 'Itens das vendas', date: 'venda' },
  { value: 'payments', label: 'Parcelas e recebimentos', date: 'venda' },
  { value: 'prescriptions', label: 'Receitas oftalmológicas', date: 'cadastro' },
  { value: 'service_orders', label: 'Ordens de serviço', date: 'cadastro' },
];

export default function Exports() {
  const { can, company } = useSession();
  const toast = useToast();
  const [entity, setEntity] = useState('clients');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [downloading, setDownloading] = useState(false);
  const selected = DATASETS.find((item) => item.value === entity);

  if (!can('manage')) {
    return <Empty title="Acesso restrito">Somente o proprietário ou gerente pode exportar dados.</Empty>;
  }

  const exportData = async (event) => {
    event.preventDefault();
    if (from && to && from > to) {
      toast.error('A data inicial deve ser anterior à data final.');
      return;
    }
    setDownloading(true);
    try {
      const filename = `ocular-${entity}-${new Date().toISOString().slice(0, 10)}.csv`;
      await downloadPost('exports', { entity, date_from: selected.date ? from : '', date_to: selected.date ? to : '' }, filename);
      toast.success('Arquivo CSV gerado.');
    } catch (error) {
      toast.error(error);
    } finally {
      setDownloading(false);
    }
  };

  return (
    <>
      <PageHeader title="Exportação de dados" subtitle={`Baixe os registros de ${company?.trade_name || company?.name || 'sua ótica'} em arquivos CSV.`} />
      <Card title="Escolha os dados">
        <form className="stack" onSubmit={exportData}>
          <Field label="Tipo de dado">
            <Select value={entity} onChange={(event) => setEntity(event.target.value)} options={DATASETS} />
          </Field>
          {selected.date && (
            <>
              <p className="subtle">Filtrar pela data de {selected.date}. Deixe as duas datas vazias para exportar todos os registros.</p>
              <div className="grid cols-2">
                <Field label="De"><Input type="date" value={from} onChange={(event) => setFrom(event.target.value)} /></Field>
                <Field label="Até"><Input type="date" value={to} onChange={(event) => setTo(event.target.value)} /></Field>
              </div>
            </>
          )}
          <p className="subtle">O CSV abre em aplicativos de planilha e inclui registros cancelados ou inativos. Cada arquivo contém apenas os dados da ótica selecionada.</p>
          <div><Button type="submit" variant="primary" icon={Download} loading={downloading}>Baixar CSV</Button></div>
        </form>
      </Card>
    </>
  );
}
