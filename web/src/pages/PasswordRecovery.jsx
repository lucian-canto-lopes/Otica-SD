import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { ArrowLeft, Mail, LockKeyhole } from 'lucide-react';
import AuthLayout from '../components/AuthLayout.jsx';
import { Button, Field, Input } from '../components/ui.jsx';
import { api } from '../lib/api.js';
import { useSession } from '../lib/session.jsx';

function RecoveryCard({ children, onSubmit }) {
  return (
    <AuthLayout>
      <form className="card card-body stack lg" style={{ width: '100%', maxWidth: 380 }} onSubmit={onSubmit}>
        {children}
      </form>
    </AuthLayout>
  );
}

function BackLink() {
  return <Link to="/" className="row"><ArrowLeft size={15} /> Voltar para entrar</Link>;
}

export function ForgotPassword() {
  const [email, setEmail] = useState('');
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  async function submit(event) {
    event.preventDefault();
    setBusy(true);
    setError('');
    try {
      const result = await api.post('forgot_password', { email: email.trim() });
      setMessage(result.message);
    } catch (err) {
      setError(err.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <RecoveryCard onSubmit={submit}>
      <div className="stack sm">
        <h1>{message ? 'Confira seu e-mail' : 'Esqueci minha senha'}</h1>
        <span role={message ? 'status' : undefined} className="muted">
          {message || 'Informe o e-mail que você usa para entrar no Ocular.'}
        </span>
      </div>
      {message ? <span className="muted">A mensagem pode levar alguns instantes. Confira também a pasta de spam.</span> : <>
        <Field label="E-mail">
          <Input type="email" aria-label="E-mail" autoComplete="email" autoFocus required maxLength={190}
            value={email} onChange={(event) => setEmail(event.target.value)} />
        </Field>
        {error && <div role="alert" className="error-text">{error}</div>}
        <Button type="submit" variant="primary" icon={Mail} loading={busy} className="block">Enviar link de recuperação</Button>
      </>}
      <BackLink />
    </RecoveryCard>
  );
}

export function ResetPassword() {
  const [params] = useSearchParams();
  const token = params.get('token') || '';
  const navigate = useNavigate();
  const { refresh } = useSession();
  const [password, setPassword] = useState('');
  const [confirmation, setConfirmation] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [done, setDone] = useState(false);
  const validLink = /^[0-9a-f]{64}$/.test(token);

  async function submit(event) {
    event.preventDefault();
    setError('');
    if (password !== confirmation) {
      setError('As senhas precisam ser iguais.');
      return;
    }
    setBusy(true);
    try {
      await api.post('reset_password', { token, password, password_confirmation: confirmation });
      setPassword('');
      setConfirmation('');
      setDone(true);
      // Remove o token usado do histórico e atualiza o estado de autenticação desta aba.
      navigate('/redefinir-senha', { replace: true });
      await refresh();
    } catch (err) {
      setError(err.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <RecoveryCard onSubmit={submit}>
      <div className="stack sm">
        <h1>{done ? 'Senha redefinida' : 'Criar uma nova senha'}</h1>
        <span className="muted" role={done ? 'status' : undefined}>
          {done ? 'Sua senha foi alterada. Você já pode entrar com a nova senha.'
            : validLink ? 'Escolha uma senha para sua conta no Ocular.' : 'Este link de recuperação é inválido ou expirou.'}
        </span>
      </div>
      {!done && validLink && <>
        <Field label="Nova senha" hint="No mínimo 8 caracteres.">
          <Input type="password" aria-label="Nova senha" required autoFocus autoComplete="new-password"
            minLength={8} maxLength={72} value={password} onChange={(event) => setPassword(event.target.value)} />
        </Field>
        <Field label="Confirmar nova senha">
          <Input type="password" aria-label="Confirmar nova senha" required autoComplete="new-password"
            minLength={8} maxLength={72} value={confirmation} onChange={(event) => setConfirmation(event.target.value)} />
        </Field>
        {error && <div className="error-text" role="alert">{error}</div>}
        <Button type="submit" variant="primary" icon={LockKeyhole} loading={busy} className="block">Redefinir senha</Button>
      </>}
      {!done && (!validLink || error) && <Link to="/esqueci-senha">Solicitar outro link</Link>}
      <BackLink />
    </RecoveryCard>
  );
}
