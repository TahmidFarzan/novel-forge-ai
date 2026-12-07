<?php

namespace Tests\Feature;

use Tests\Concerns\UsesNovelFixtures;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use UsesNovelFixtures;

    public function test_the_root_redirects_to_the_home_page(): void
    {
        $this->setUpNovelFixtures();

        $this->get('/')->assertRedirect('/home');

        $this->get('/home', [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => 'v'.now()->format('dmY'),
        ])->assertOk()->assertJsonPath('component', 'Home');
    }
}
