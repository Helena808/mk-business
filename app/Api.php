<?php

namespace App;
/*
	task
	1. Напишите функцию подготовки строки, которая заполняет шаблон данными из указанного объекта
	2. Пришлите код целиком, чтобы можно его было проверить
	3. Придерживайтесь code style текущего задания
	4. По необходимости - можете дописать код, методы
	5. Разместите код в гите и пришлите ссылку
*/

/**
 * Класс для работы с API
 *
 * @author		Elena Sterkhova
 * @version		v.1.0 (23/10/2025)
 */
class Api
{
    public function __construct() {}

    /**
     * Заполняет строковый шаблон template данными из объекта object
     *
     * @author		Elena Sterkhova
     * @version		v.1.0 (23/10/2025)
     * @param		array $array
     * @param		string $template
     * @return		string
     */
    public function get_api_path(array $array, string $template) : string
    {
        $pattern = '/\/%([a-zA-Z]+)%/';

        return preg_replace_callback($pattern, function ($matches) use ($array) {
            $path_key = $matches[1];
            $encoded_path_value = rawurlencode($array[$path_key]);
            return "/$encoded_path_value" ?? $matches[0];
        }, $template);
    }
}



