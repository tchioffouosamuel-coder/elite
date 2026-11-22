@php
    // $roles: array of ['fr' => ..., 'en' => ..., 'visa' => bool]
    // $school (optionnel) : cachet + signature scannés, composés en une seule
    // image (la signature traverse le cachet) à afficher sur la case du
    // signataire de l'établissement (`'visa' => true`), plutôt que de laisser
    // une ligne vide dans un document qui les a déjà en pièce jointe numérique.
    $visa = isset($school) ? (new \App\Services\VisaComposeService)->chemin($school) : null;
@endphp
<table class="signatures">
    <tr>
        @foreach ($roles as $role)
            <td>
                @if (($role['visa'] ?? false) && $visa)
                    <div><img src="{{ $visa }}" style="height:40px;"></div>
                @endif
                <div class="role-fr">{{ $role['fr'] }}</div>
                <div class="role-en">{{ $role['en'] }}</div>
            </td>
        @endforeach
    </tr>
</table>
