import { BarChart3, Glasses, Megaphone, MessageCircle } from 'lucide-react';

export default function AuthLayout({ children }) {
  return (
    <div className="login-page">
      <div className="login-art">
        <div className="row" style={{ gap: 12 }}>
          <span className="brand-mark" style={{ background: '#fff', color: 'var(--brand)' }}>
            <Glasses size={20} />
          </span>
          <strong style={{ fontSize: 20 }}>Ocular</strong>
        </div>
        <div className="stack lg" style={{ maxWidth: 440 }}>
          <h1 style={{ fontSize: 34, lineHeight: 1.15 }}>Relacionamento e gestão para óticas, num só lugar.</h1>
          <div className="stack">
            <span className="row"><MessageCircle size={18} /> Atendimento e campanhas pelo WhatsApp</span>
            <span className="row"><Glasses size={18} /> Vendas, receitas e ordens de serviço</span>
            <span className="row"><Megaphone size={18} /> Automações de aniversário, receita e pós-venda</span>
            <span className="row"><BarChart3 size={18} /> Relatórios flexíveis e indicadores</span>
          </div>
        </div>
        <span style={{ opacity: 0.7, fontSize: 12 }}>© {new Date().getFullYear()} Ocular CRM</span>
      </div>
      <div className="login-form">{children}</div>
    </div>
  );
}
