<!doctype html>
<html lang="pt-BR"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Meus materiais</title>
<h1>Materiais de {{ $organization->name }}</h1>
@if(session('status')) <p>{{ session('status') }}</p> @endif
@if($errors->any()) <p>{{ $errors->first() }}</p> @endif
<form method="POST" action="{{ route('digital-portal.request', $organization->id) }}">@csrf
<label>E-mail da compra <input name="email" type="email" required></label>
<button>Receber link de acesso</button>
</form></html>
