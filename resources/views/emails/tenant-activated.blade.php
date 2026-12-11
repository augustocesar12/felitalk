<h1>FeliTalk ativado</h1>
<p>A organização <strong>{{ $organization->name }}</strong> foi ativada no FeliTalk.</p>
<p>Administrador: {{ $administrator->name }} ({{ $administrator->email }}).</p>
<p>A licença foi provisionada. A configuração da empresa e a ativação de automações são etapas separadas.</p>
<p><a href="{{ rtrim($accessUrl, '/') }}/onboarding">Configurar minha empresa no FeliTalk Web</a></p>
<p>Após a configuração, os usuários podem acessar os recursos autorizados pelo plano.</p>
