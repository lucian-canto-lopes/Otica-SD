import { useState } from 'react';
import { Download, RefreshCw, Send } from 'lucide-react';
import { api, apiUrl } from '../../lib/api.js';
import { useApi } from '../../lib/hooks.js';
import { Badge, Button, Card, Checkbox, Field, Input, Loading, Select, useToast } from '../../components/ui.jsx';

const TAX_CODES = ['04', '06', '07', '08', '09'];
const DOCUMENT_STATUS = {
  sending: { label: 'Em processamento', tone: 'warning' },
  pending: { label: 'Aguardando confirmação', tone: 'warning' },
  not_found: { label: 'Chave não localizada', tone: 'warning' },
  authorized: { label: 'Autorizada em homologação', tone: 'success' },
  rejected: { label: 'Rejeitada', tone: 'danger' },
  denied: { label: 'Denegada', tone: 'danger' },
};

function PilotForm({ onSubmit, busy }) {
  const [rtcMode, setRtcMode] = useState('');
  const fields = [
    ['operation', 'Natureza da operação', 60],
    ['gtin', 'GTIN ou SEM GTIN', 14],
  ];
  const rtcFields = [
    ['cst', 'CST do IBS/CBS', 3],
    ['classification', 'Classificação tributária (cClassTrib)', 6],
    ['ibs_rate', 'Alíquota do IBS (%)', 16],
    ['ibs_amount', 'Valor do IBS (R$)', 14],
    ['cbs_rate', 'Alíquota da CBS (%)', 16],
    ['cbs_amount', 'Valor da CBS (R$)', 14],
  ];
  const renderField = ([name, label, maxLength]) => (
    <Field key={name} label={label}><Input name={name} aria-label={label} maxLength={maxLength} required /></Field>
  );

  return (
    <form className="stack" onSubmit={(event) => {
      event.preventDefault();
      const data = Object.fromEntries(new FormData(event.currentTarget));
      onSubmit({ ...data, reviewed: data.reviewed === 'on' });
    }}>
      <div className="grid cols-2">
        {fields.map(renderField)}
        {['PIS', 'COFINS'].map((tax) => (
          <Field key={tax} label={`CST de ${tax}`}>
            <Select name={tax.toLowerCase()} aria-label={`CST de ${tax}`} placeholder="Selecione" options={TAX_CODES} required />
          </Field>
        ))}
        <Field label="IBS/CBS no cenário piloto">
          <Select name="rtc_mode" aria-label="IBS/CBS" required placeholder="Selecione" value={rtcMode}
            onChange={(event) => setRtcMode(event.target.value)}
            options={[{ value: 'not_applicable', label: 'Dispensado para este teste' }, { value: 'simples', label: 'Grupo do Simples Nacional' }]} />
        </Field>
      </div>
      {rtcMode === 'simples' && <div className="grid cols-2">{rtcFields.map(renderField)}</div>}
      <Checkbox name="reviewed" required label="Confirmei com a contabilidade os códigos, tributos e dados desta venda presencial, sem frete e à vista em dinheiro." />
      <div><Button type="submit" variant="primary" icon={Send} loading={busy}>Transmitir em homologação</Button></div>
    </form>
  );
}

export default function FiscalHomologation({ saleId }) {
  const toast = useToast();
  const { data, error, loading, reload } = useApi('fiscal_homologation', { sale_id: saleId }, { keepPrevious: false });
  const [busy, setBusy] = useState(false);
  const [form, setForm] = useState(false);
  const [errors, setErrors] = useState([]);
  const documents = data?.documents || [];
  const document = documents[0];
  const consulting = ['sending', 'pending', 'not_found'].includes(document?.status);

  async function run(action, fields = {}) {
    setBusy(true);
    setErrors([]);
    try {
      const result = await api.post('fiscal_homologation', {
        ...fields, action, sale_id: Number(saleId), document_id: document?.id ?? null,
      });
      setForm(false);
      if (result.document.status === 'authorized') {
        toast.success('NF-e autorizada em homologação');
      }
    } catch (err) {
      const details = err.data?.schema_errors ?? err.data?.issues?.map((issue) => issue.message) ?? [];
      setErrors([err.message, ...details]);
    } finally {
      setBusy(false);
      reload();
    }
  }

  return (
    <Card title="Homologação da NF-e na SEFAZ">
      <div className="stack sm">
        <p className="muted">Envio de teste da NF-e modelo 55, sem valor fiscal.</p>
        {loading && !data ? <Loading inline /> : error ? (
          <div className="row wrap" role="alert">
            <span className="error-text">{error.message}</span>
            <Button size="sm" onClick={reload}>Tentar novamente</Button>
          </div>
        ) : data && <>
          <div className="row wrap">
            {data.authority && <span className="subtle">Autorizadora: {data.authority}</span>}
            <span className="subtle">Certificado A1: {data.certificate.chain_checked ? 'cadeia validada' : 'aguardando configuração'}</span>
          </div>
          {data.issues.length > 0 && <ul className="stack sm">
            {data.issues.map((issue) => <li key={issue.code}>
              {issue.message}{issue.href && <> · <a href={'#' + issue.href}>Ver dados</a></>}
            </li>)}
          </ul>}
          {document && <div className="stack sm">
            <div className="row wrap">
              <Badge tone={DOCUMENT_STATUS[document.status].tone}>{DOCUMENT_STATUS[document.status].label}</Badge>
              <span>NF-e {document.number}, série {document.series}</span>
            </div>
            <span className="subtle" style={{ overflowWrap: 'anywhere' }}>Chave: {document.access_key}</span>
            {document.reason && <span>{document.cstat && `${document.cstat} · `}{document.reason}</span>}
            {document.protocol && <span>Protocolo: {document.protocol}</span>}
            {document.receipt && !document.protocol && <span>Recibo: {document.receipt}</span>}
            <div className="row wrap">
              <a className="btn sm" href={apiUrl('fiscal_homologation', {
                sale_id: saleId, document_id: document.id, download: document.protocol ? 'authorized' : 'signed',
              })}><Download size={15} /> {document.protocol ? 'XML com protocolo' : 'XML assinado'}</a>
              {consulting && data.can_reconcile && <Button size="sm" icon={RefreshCw} disabled={busy} onClick={() => run('consult')}>Consultar SEFAZ</Button>}
              {document.status === 'not_found' && data.can_reconcile && <Button size="sm" disabled={busy} onClick={() => run('resend')}>Reenviar o mesmo XML</Button>}
            </div>
          </div>}
          {documents.length > 1 && <details>
            <summary>Tentativas anteriores</summary>
            <ul className="stack sm">{documents.slice(1).map((entry) => <li key={entry.id}>
              NF-e {entry.number}, série {entry.series} · {DOCUMENT_STATUS[entry.status].label}
              {entry.reason && <> · {entry.reason}</>} · <a href={apiUrl('fiscal_homologation', {
                sale_id: saleId, document_id: entry.id, download: 'signed',
              })}>XML</a>
            </li>)}</ul>
          </details>}
          {data.ready && (!document || document.status === 'rejected') && (
            form ? <PilotForm onSubmit={(fields) => run('authorize', fields)} busy={busy} /> : (
              <div><Button variant="primary" icon={Send} onClick={() => setForm(true)}>
                {document ? 'Preparar nova tentativa' : 'Preparar envio'}
              </Button></div>
            )
          )}
          {errors.length > 0 && <ul className="error-text" role="alert">
            {errors.map((message, index) => <li key={index}>{message}</li>)}
          </ul>}
        </>}
      </div>
    </Card>
  );
}
