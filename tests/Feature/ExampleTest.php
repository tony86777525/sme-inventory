<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_home_page_leads_to_the_inventory_panel(): void
    {
        $this->get('/')->assertRedirect('/admin');
    }
}
