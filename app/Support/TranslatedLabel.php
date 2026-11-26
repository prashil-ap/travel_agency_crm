<?php

namespace App\Support;

/**
 * For enums: label() returns the English label from englishLabel() passed through the translator
 * (lang/ar.json), so statuses and options follow the user's language everywhere they are shown.
 * Keep englishLabel() for anything that must stay stable (logs, exports keyed in English).
 */
trait TranslatedLabel
{
    abstract public function englishLabel(): string;

    public function label(): string
    {
        return __($this->englishLabel());
    }
}
