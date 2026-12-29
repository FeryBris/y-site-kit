<?php

namespace YSiteKit\UiTexts;

use Illuminate\Support\Collection;

/** The UI texts the code ships with (`ui_texts.source`): what ui-texts:sync inserts and the others compare with. */
interface UiTextSource
{
    /** Whether it can be read here (FreshUiTexts needs pdo_sqlite). */
    public function isSupported(): bool;

    /** @return Collection<int, object{context: string, key: string, language: string, value: ?string, type?: string}> */
    public function load(): Collection;
}
