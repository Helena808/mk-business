<?php

namespace Tests;

use App\Api;
use PHPUnit\Framework\TestCase;

/**
 * Тест для проверки класса Api
 *
 * @author
 * @version		v.1.0 (dd/mm/yyyy)
 */
class ApiTest extends TestCase
{
    public Api $api;

    public function setUp() : void
    {
        parent::setUp();
        $this->api = new Api();
    }

    public static function provideApiPathData() : array
    {
        return [
            [['id' => 20, 'name' => 'John Dow'], "/api/items/%id%/%name%", '/api/items/20/John%20Dow'],
            [['id' => 20, 'role' => 'QA'], "/api/items/%id%/%role%", '/api/items/20/QA'],
            [['id' => 20, 'salary' => '100'], "/api/items/%id%/%salary%", '/api/items/20/100']
        ];
    }

    /**
     *
     * @dataProvider provideApiPathData
     */
    #[\PHPUnit\Framework\Attributes\Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('provideApiPathData')]
    public function check_api_path_test(array $user_data, string $api_path_template, string $expected_path) : void
    {
        $api_path = $this->api->get_api_path($user_data, $api_path_template);
        $this->assertEquals($api_path, $expected_path);
        echo json_encode($api_path, JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE);
    }
}
