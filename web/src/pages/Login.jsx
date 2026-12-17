import { useState } from 'react';
import { LogIn } from 'lucide-react';
import { Link } from 'react-router-dom';
import AuthLayout from '../components/AuthLayout.jsx';
import { useSession } from '../lib/session.jsx';
import { Button, Field, Input } from '../components/ui.jsx';

export default function Login() {
  const { login } = useSession();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);

  const submit = async (event) => {
    event.preventDefault();
    setError('');
    setLoading(true);
    try {
      await login(email.trim(), password);
    } catch (err) {
      setError(err.message);
    } finally {
      setLoading(false);
    }
  };

  return (
    <AuthLayout>
      <form className="card card-body stack lg" style={{ width: '100%', maxWidth: 380 }} onSubmit={submit}>
        <div className="stack sm">
          <h1>Entrar</h1>
          <span className="muted">Use o e-mail e a senha cadastrados para sua ótica.</span>
        </div>
        <Field label="E-mail">
          <Input type="email" autoComplete="username" required autoFocus value={email} onChange={(e) => setEmail(e.target.value)} />
        </Field>
        <Field label="Senha">
          <Input type="password" autoComplete="current-password" required value={password} onChange={(e) => setPassword(e.target.value)} />
        </Field>
        <Link to="/esqueci-senha">Esqueci minha senha</Link>
        {error && <div className="error-text">{error}</div>}
        <Button type="submit" variant="primary" icon={LogIn} loading={loading} className="block">
          Entrar
        </Button>
      </form>
    </AuthLayout>
  );
}
