<?php

declare(strict_types=1);

namespace App\Service\Account;

/** Nature de la modification de profil appliquée. */
enum ProfileChange
{
    /** Rien n'a changé : aucune écriture. */
    case None;
    /** Prénom et/ou nom seulement. */
    case Details;
    /** L'email a changé (avec ou sans prénom / nom). */
    case Email;
}
