<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Palmarès — {{ \App\Support\LibelleTrimestre::fr($trimestre) }}</title>
@include('pdf.partials.styles')
<style>
    .rang { font-weight: bold; color: #39b54a; }
</style>
</head>
<body>

@include('pdf.partials.filigrane', ['school' => $school])

@include('pdf.partials.header', ['school' => $school])

<div class="doc-title">
    <div class="fr">Palmarès — {{ \App\Support\LibelleTrimestre::fr($trimestre) }}</div>
    <div class="en">Honour roll — {{ \App\Support\LibelleTrimestre::en($trimestre) }}</div>
    <div class="meta">
        Année scolaire {{ $trimestre->anneeScolaire->libelle }}
        @if($classeLabel) · {{ $classeLabel }} @endif
        {{-- Les seuils sont réglés école par école : sur un palmarès de
             complexe, en annoncer un seul vaudrait pour une partie du
             tableau seulement. --}}
        @if($seuilMoyenne !== null)
            — seuil : moyenne ≥ {{ $seuilMoyenne }}, absences non justifiées &lt; {{ $seuilAbsences }}h
        @else
            — seuils propres à chaque établissement du complexe
        @endif
    </div>
</div>

<table class="datatable">
    <thead>
        <tr>
            <th style="width:8%;">#</th>
            <th class="text-left">Élève / Student</th>
            @if($multiEcoles)<th>École / School</th>@endif
            <th>Classe / Class</th>
            <th style="width:16%;">Moyenne / Average</th>
        </tr>
    </thead>
    <tbody>
    @forelse ($eleves as $i => $row)
        <tr>
            <td class="rang">{{ $i + 1 }}</td>
            <td class="text-left">{{ $row['eleve']->nom_complet }}</td>
            @if($multiEcoles)<td>{{ $row['eleve']->classe?->school?->name }}</td>@endif
            <td>{{ $row['eleve']->classe?->nom }}</td>
            <td><strong>{{ number_format($row['moyenne'], 2) }}</strong></td>
        </tr>
    @empty
        <tr><td colspan="{{ $multiEcoles ? 5 : 4 }}" style="color:#888;">Aucun élève ne remplit les conditions ce trimestre.</td></tr>
    @endforelse
    </tbody>
</table>

@include('pdf.partials.signatures', ['school' => $school, 'roles' => [
    ['fr' => 'Le Censeur / Surveillant Général', 'en' => 'Vice-Principal / Discipline Master'],
    ['fr' => \App\Support\TitreSignataire::fr($school), 'en' => \App\Support\TitreSignataire::en($school, false), 'visa' => true],
]])

</body>
</html>
