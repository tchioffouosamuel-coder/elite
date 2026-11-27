<?php

namespace App\Console\Commands;

use App\Models\Classe;
use App\Models\User;
use App\Support\FonctionRoles;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Explique, pour un compte donné, ce qu'il voit et POURQUOI — les deux
 * filtres qui se superposent sans jamais se montrer à l'écran :
 *
 * 1. **Le périmètre école** ({@see User::ecolesAccessibles()}, appliqué par
 *    `ScopeEtablissement`) : son école principale, plus celles ajoutées sur
 *    l'écran « Attribuer des écoles ».
 * 2. **Le bornage par classes** ({@see \App\Support\Perimetre::estBorne()}) :
 *    quatre métiers (enseignant, censeur, surveillant général, conseiller
 *    d'orientation) ne voient que les classes qui leur sont confiées —
 *    partout, y compris dans les autres écoles de leur périmètre.
 *
 * Un compte « rattaché aux trois écoles » qui n'en voit pourtant qu'une peut
 * butter sur l'un ou sur l'autre, et rien à l'écran ne dit lequel. D'où cette
 * commande, à lancer sur le serveur :
 *
 *     php artisan compte:perimetre ngossiba
 */
class ExpliquerPerimetreCompte extends Command
{
    protected $signature = 'compte:perimetre {recherche : e-mail, identifiant, nom du compte ou nom de l\'agent}';

    protected $description = "Explique ce qu'un compte voit : écoles accessibles, bornage par classes, et la raison de chacun.";

    public function handle(): int
    {
        $recherche = trim((string) $this->argument('recherche'));

        $comptes = User::query()
            ->where(fn (Builder $q) => $q
                ->where('email', 'like', "%{$recherche}%")
                ->orWhere('name', 'like', "%{$recherche}%")
                ->orWhereHas('personnel', fn (Builder $p) => $p->where('nom_complet', 'like', "%{$recherche}%")))
            ->with(['school', 'schools', 'personnel.fonctionReference'])
            ->get();

        if ($comptes->isEmpty()) {
            $this->error("Aucun compte ne correspond à « {$recherche} ».");

            return self::FAILURE;
        }

        foreach ($comptes as $compte) {
            $this->expliquer($compte);
        }

        return self::SUCCESS;
    }

    private function expliquer(User $compte): void
    {
        $this->newLine();
        $this->line("<options=bold>Compte #{$compte->id} — {$compte->name}</> <fg=gray>({$compte->email})</>");

        $fonction = $compte->fonction()?->label_fr;
        $role = FonctionRoles::role($fonction);

        $this->line('  Fonction        : '.($fonction ?? '<fg=yellow>aucune fiche personnel / aucune fonction</>'));
        $this->line('  Rôle déduit     : '.($role ?? '<fg=yellow>non reconnu — la fonction n\'ouvre aucun privilège par défaut</>'));
        $this->line('  Rôles attribués : '.($compte->getRoleNames()->implode(', ') ?: '—'));

        // ── 1. Périmètre école
        $accessibles = $compte->ecolesAccessibles();
        $this->newLine();
        $this->line('  <options=bold>Écoles accessibles</>');
        $this->line('    Principale (users.school_id) : '.($compte->school?->name ?? '—'));
        $this->line('    Ajoutées (school_user)       : '.($compte->schools->pluck('name')->implode(' · ') ?: '<fg=yellow>aucune</>'));
        $this->line('    => effectivement visibles    : '.($accessibles->pluck('name')->implode(' · ') ?: '<fg=red>AUCUNE</>'));

        if ($accessibles->count() <= 1) {
            $this->line("    <fg=yellow>Une seule école : ajoutez les autres depuis Comptes → « Attribuer des écoles ».</>");
        } else {
            $this->line('    <fg=green>Mode agrégé : sans en-tête X-School-Id, les listes couvrent ces écoles.</>');
        }

        // Une école inactive est retirée par `ecolesAccessibles()` sans bruit.
        $inactives = collect([$compte->school])->merge($compte->schools)
            ->filter()->unique('id')->reject->is_active;
        if ($inactives->isNotEmpty()) {
            $this->line('    <fg=red>Écarté car école désactivée : '.$inactives->pluck('name')->implode(' · ').'</>');
        }

        // ── 2. Bornage par classes
        $perimetre = $compte->perimetre();
        $this->newLine();
        $this->line('  <options=bold>Bornage par classes</>');

        if (! $perimetre->estBorne()) {
            $this->line('    <fg=green>Non borné : toutes les classes de ses écoles accessibles.</>');

            return;
        }

        $classes = $perimetre->classes() ?? [];
        $this->line("    <fg=red>Borné</> — métier à périmètre nominatif ({$role}) : ne voit que les classes qui lui sont confiées.");
        $this->line('    Classes enseignées : '.$this->nommer($perimetre->classesEnseignees()));

        foreach ($perimetre->attributions() as $code => $ids) {
            $this->line("    Attribution {$code} : ".$this->nommer($ids));
        }

        $this->line('    => '.count($classes).' classe(s) au total, toutes écoles confondues.');
        $this->line("    <fg=yellow>C'est ce bornage, et non le périmètre école, qui masque les autres</>");
        $this->line('    <fg=yellow>établissements : les ajouter ne suffira pas tant que la fonction reste celle-ci.</>');
    }

    /**
     * Des noms de classes plutôt que des identifiants, avec leur école : la
     * question posée est justement « pourquoi pas les autres établissements ».
     *
     * @param  list<int>  $ids
     */
    private function nommer(array $ids): string
    {
        if ($ids === []) {
            return 'aucune';
        }

        return Classe::with('school:id,name')
            ->whereIn('id', $ids)
            ->orderBy('nom')
            ->get(['id', 'nom', 'school_id'])
            ->map(fn (Classe $c) => $c->nom.' <fg=gray>('.($c->school?->name ?? '?').')</>')
            ->implode(', ');
    }
}
