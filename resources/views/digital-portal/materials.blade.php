<!doctype html>
<html lang="pt-BR"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Meus materiais</title><h1>Meus materiais</h1>
<ul>@forelse($links as $link)<li><a href="{{ $link['url'] }}">{{ $link['name'] }}</a></li>
@empty <li>Nenhum material disponível.</li> @endforelse</ul>
<form method="POST" action="{{ route('digital-portal.logout') }}">@csrf<button>Sair</button></form></html>
