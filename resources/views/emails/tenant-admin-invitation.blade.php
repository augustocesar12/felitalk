<h1>Seu acesso ao FeliTalk foi criado</h1>
<p>Olá, {{ $user->name }}.</p>
<p>Você foi definido como administrador da organização <strong>{{ $organization->name }}</strong> no FeliTalk.</p>
<p><a href="{{ $setupUrl }}">Definir minha senha e acessar</a></p>
<p>Este link é pessoal e temporário. Depois da definição da senha, acesse <a href="{{ $accessUrl }}">{{ $accessUrl }}</a>.</p>
