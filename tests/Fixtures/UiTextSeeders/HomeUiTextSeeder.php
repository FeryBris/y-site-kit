<?php

namespace YSiteKit\Tests\Fixtures\UiTextSeeders;

use YSiteKit\UiTexts\Seeders\UiTextSeeder;

class HomeUiTextSeeder extends UiTextSeeder
{
    protected function context(): string
    {
        return 'page.home';
    }

    protected function texts(): array
    {
        return [
            'sk' => ['title' => 'Vitajte', 'intro' => '<p>Úvod</p>'],
            'cs' => ['title' => 'Vítejte'],
        ];
    }

    protected function htmlKeys(): array
    {
        return ['intro'];
    }
}
