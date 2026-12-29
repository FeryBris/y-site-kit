<?php

namespace YSiteKit\Tests\Fixtures\UiTextSeeders;

use YSiteKit\UiTexts\Seeders\UiTextSeeder;

/** The default language's texts only. */
class FooterUiTextSeeder extends UiTextSeeder
{
    protected function context(): string
    {
        return 'ui.footer';
    }

    protected function texts(): array
    {
        return ['tagline' => 'Spolu'];
    }
}
