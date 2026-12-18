<?php

namespace Libs;

use InvalidArgumentException;

/**
 * Validacion de los datos que llegan a la API.
 *
 * Cada metodo devuelve el valor limpio o lanza InvalidArgumentException con un
 * mensaje que se puede mostrar al cliente.
 *
 * IMPORTANTE: esta clase comprueba que cada dato tenga el formato esperado, pero
 * lo que evita la inyeccion SQL son las consultas preparadas. En los modelos:
 *
 *   BIEN: $stmt = $db->prepare("... WHERE ID = ?"); $stmt->execute([$id]);
 *   MAL:  $db->prepare("... WHERE ID = {$id}");
 *
 * No se buscan palabras como SELECT o DROP: un producto puede llamarse
 * "Teclado Select" y ese filtro se esquiva con facilidad.
 */
final class InputFilter
{
	// ------------------------------------------------------------------
	// Cuerpo de la peticion
	// ------------------------------------------------------------------

	/** Cuerpo JSON que debe ser una lista: [ {...}, {...} ] */
	public static function jsonList(string $body): array
	{
		$data = json_decode($body);
		if (!is_array($data)) {
			throw new InvalidArgumentException('Debe enviar una lista JSON, por ejemplo [{...}]');
		}
		return $data;
	}

	/** Cuerpo JSON que debe ser un objeto: {...} */
	public static function jsonObject(string $body): object
	{
		$data = json_decode($body);
		if (!is_object($data)) {
			throw new InvalidArgumentException('Debe enviar un objeto JSON, por ejemplo {...}');
		}
		return $data;
	}

	/** Lee un campo obligatorio de un objeto. */
	public static function field($item, string $name)
	{
		if (!is_object($item)) {
			throw new InvalidArgumentException('Cada elemento de la lista debe ser un objeto');
		}
		if (!isset($item->$name)) {
			throw new InvalidArgumentException("Falta el campo $name");
		}
		return $item->$name;
	}

	// ------------------------------------------------------------------
	// Tipos de dato. Los numeros se devuelven como llegaron ("10" sigue
	// siendo "10") para no cambiar las respuestas que ya recibe el cliente.
	// ------------------------------------------------------------------

	/** ID de base de datos: entero mayor que cero. */
	public static function id($value, string $name)
	{
		if (!preg_match('/^[1-9]\d{0,17}$/D', self::scalar($value, $name))) {
			throw new InvalidArgumentException("$name debe ser un numero entero mayor que cero");
		}
		return $value;
	}

	/** Precio: numero de cero en adelante, con hasta 6 decimales. */
	public static function price($value, string $name)
	{
		if (!preg_match('/^\d{1,12}(\.\d{1,6})?$/D', self::scalar($value, $name))) {
			throw new InvalidArgumentException("$name debe ser un numero mayor o igual que cero");
		}
		return $value;
	}

	/** Cantidad de stock: como el precio, pero admite negativos. */
	public static function quantity($value, string $name)
	{
		if (!preg_match('/^-?\d{1,12}(\.\d{1,6})?$/D', self::scalar($value, $name))) {
			throw new InvalidArgumentException("$name debe ser un numero");
		}
		return $value;
	}

	/** Codigo interno: letras, numeros, espacio y . _ - / */
	public static function code($value, string $name, int $max = 50)
	{
		$text = self::scalar($value, $name);
		if (strlen($text) > $max || !preg_match('/^[A-Za-z0-9 ._\-\/]+$/D', $text)) {
			throw new InvalidArgumentException("$name tiene caracteres no permitidos o es demasiado largo");
		}
		return $value;
	}

	/**
	 * Texto libre (nombre de producto). Acepta comillas, tildes y simbolos.
	 * Cambia saltos de linea y caracteres de control por espacios, y rechaza
	 * etiquetas HTML para que nadie pueda guardar un <script> en la tienda.
	 */
	public static function text($value, string $name, int $max = 255): string
	{
		$text = self::scalar($value, $name);
		$text = trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));
		if ($text === '') {
			throw new InvalidArgumentException("$name no puede estar vacio");
		}
		if (mb_strlen($text, 'UTF-8') > $max) {
			throw new InvalidArgumentException("$name supera los $max caracteres");
		}
		if (preg_match('/<\s*[a-z\/!?]/i', $text)) {
			throw new InvalidArgumentException("$name no puede contener HTML");
		}
		return $text;
	}

	// ------------------------------------------------------------------
	// Rutas (cache): se usan para borrar archivos, asi que no pueden
	// contener ".." ni salir de la carpeta de cache.
	// ------------------------------------------------------------------

	/** Ruta de una URL sin "/" al inicio ni al final. Acepta URL completa o solo la ruta. */
	public static function urlPath($value, string $name): string
	{
		$url = self::scalar($value, $name);
		$path = trim(parse_url($url, PHP_URL_PATH) ?: $url, '/');
		if (strpos($path, '..') !== false || !preg_match('/^[\p{L}\p{N}\-_.~%\/]*$/Du', $path)) {
			throw new InvalidArgumentException("$name no es una ruta valida");
		}
		return $path;
	}

	/** Slug de producto: un solo tramo de la URL, sin "/". */
	public static function slug($value, string $name): string
	{
		$slug = self::scalar($value, $name);
		if (strpos($slug, '..') !== false || !preg_match('/^[\p{L}\p{N}\-_.~%]{1,200}$/Du', $slug)) {
			throw new InvalidArgumentException("$name no es un slug valido");
		}
		return $slug;
	}

	// ------------------------------------------------------------------

	/** Solo texto o numeros: rechaza listas, objetos, null y true/false. */
	private static function scalar($value, string $name): string
	{
		if (!is_string($value) && !is_int($value) && !is_float($value)) {
			throw new InvalidArgumentException("$name tiene un tipo de dato no valido");
		}
		return (string)$value;
	}
}
