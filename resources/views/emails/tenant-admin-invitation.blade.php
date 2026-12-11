<h1>Seu acesso ao FeliTalk foi criado</h1>
<p>Olá, {{ $user->name }}.</p>
<p>Você foi definido como administrador da organização <strong>{{ $organization->name }}</strong> no FeliTalk.</p>
<p><a href="{{ $setupUrl }}">Definir senha e configurar minha empresa</a></p>
<p>Depois de definir a senha, conclua a <a href="{{ rtrim($accessUrl, '/') }}/onboarding">configuração inicial no FeliTalk Web</a>. Conecte o WhatsApp, configure departamentos, equipe e os recursos contratados. Se sua licença incluir o aplicativo, utilize-o para a operação após a configuração.</p>
<p>Este link é pessoal e temporário. Depois da definição da senha, acesse <a href="{{ $accessUrl }}">{{ $accessUrl }}</a>.</p>
