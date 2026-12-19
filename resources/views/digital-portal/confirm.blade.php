<!doctype html>
<html lang="pt-BR"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Confirmar acesso</title><h1>Confirmar acesso aos materiais</h1>
<form method="POST" action="{{ route('digital-portal.consume', $token) }}">@csrf
<button>Acessar materiais</button></form></html>
