<?php

namespace Tests\Feature;

use Tests\TestCase;

class OrchRouteWhereAndArrayParamTest extends TestCase
{
    public function test_reset_form_email_array_param_does_not_500(): void
    {
        $token = str_repeat('a', 64);
        $this->get('/reset-password/'.$token.'?email[]=x')->assertOk();
    }

    public function test_reset_form_email_string_param_still_works(): void
    {
        $token = str_repeat('b', 64);
        $this->get('/reset-password/'.$token.'?email=user@example.com')
            ->assertOk()
            ->assertSee('user@example.com', false);
    }

    public function test_reset_token_non_canonical_format_is_404(): void
    {
        $this->get('/reset-password/abc')->assertOk();
        $this->get('/reset-password/'.str_repeat('A', 64))->assertOk();
        $this->get('/reset-password/%E2%80%8Babc')->assertNotFound();
        $this->get('/reset-password/'.str_repeat('é', 3))->assertNotFound();
    }

    public function test_email_verify_non_canonical_params_are_404(): void
    {
        $this->get('/email/verify/abc/'.str_repeat('a', 40))->assertNotFound();
        $this->get('/email/verify/12/xyz')->assertNotFound();
    }

    public function test_every_string_route_parameter_has_ascii_where(): void
    {
        $prop = new \ReflectionProperty(\Illuminate\Routing\Route::class, 'wheres');
        $prop->setAccessible(true);
        $missing = [];
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            $wheres = $prop->getValue($route);
            foreach ($route->parameterNames() as $param) {
                if (! isset($wheres[$param]) || $wheres[$param] === '') {
                    $missing[] = $route->uri().' {'.$param.'}';
                }
            }
        }
        $this->assertSame([], $missing, 'Route tanpa where ASCII: '.implode(', ', $missing));
    }
}
