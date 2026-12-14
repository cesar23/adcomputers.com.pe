<?php
/**
 * Tests unitarios de Solu_Admin_Utils_StringUtils
 *
 * Ubicación: solu-admin-utils/tests/Unit/StringUtilsTest.php
 *
 * Ejecutar solo estos tests:
 *   vendor/bin/phpunit --testdox --filter StringUtils
 *
 * Estructura de cada test (patrón AAA):
 *   1. Arrange → preparar el dato de entrada
 *   2. Act     → llamar al método
 *   3. Assert  → comprobar que el resultado es el esperado
 */

use PHPUnit\Framework\TestCase;

// StringUtils.php hace "exit" si ABSPATH no existe (protección de WordPress).
// Si el bootstrap de PHPUnit no lo define, lo definimos aquí.
if (!defined('ABSPATH')) {
  define('ABSPATH', __DIR__ . '/');
}

// tests/Unit/ → subir 2 niveles = raíz del plugin
require_once dirname(__DIR__, 2) . '/utils/StringUtils.php';

class StringUtilsTest extends TestCase
{
  /** @var Solu_Admin_Utils_StringUtils */
  private $s;

  // Se ejecuta antes de CADA test: instancia nueva y limpia
  protected function setUp(): void
  {
    $this->s = new Solu_Admin_Utils_StringUtils();
  }

  // ── random() ────────────────────────────────────────────
  // Estos 3 tests cubren las líneas nuevas que marcaba SonarCloud:
  // el return temprano, el bucle con random_int y el return final.

  public function test_random_devuelve_la_longitud_pedida(): void
  {
    $result = $this->s->random(16);

    $this->assertSame(16, strlen($result));
    $this->assertMatchesRegularExpression('/^[a-zA-Z0-9]{16}$/', $result);
  }

  public function test_random_usa_solo_los_caracteres_indicados(): void
  {
    $this->assertSame('xxxxxxxx', $this->s->random(8, 'x'));
    $this->assertMatchesRegularExpression('/^[ab]{20}$/', $this->s->random(20, 'ab'));
  }

  public function test_random_devuelve_vacio_si_longitud_o_caracteres_invalidos(): void
  {
    $this->assertSame('', $this->s->random(0));
    $this->assertSame('', $this->s->random(-5));
    $this->assertSame('', $this->s->random(5, ''));
  }

  public function test_random_genera_valores_distintos(): void
  {
    // Con 32 caracteres, que dos llamadas coincidan es prácticamente imposible
    $this->assertNotSame($this->s->random(32), $this->s->random(32));
  }

  // ── truncate() ──────────────────────────────────────────

  public function test_truncate_corta_y_anade_sufijo(): void
  {
    $this->assertSame('Hola...', $this->s->truncate('Hola mundo', 4));
    $this->assertSame('Hola…', $this->s->truncate('Hola mundo', 4, '…'));
  }

  public function test_truncate_no_modifica_textos_cortos(): void
  {
    $this->assertSame('Hola', $this->s->truncate('Hola', 10));
  }

  // ── Conversión de formato ───────────────────────────────

  public function test_conversiones_de_case(): void
  {
    $this->assertSame('holaMundoBonitoEjemplo', $this->s->toCamelCase('hola-mundo_bonito ejemplo'));
    $this->assertSame('HolaMundoBonito', $this->s->toPascalCase('hola-mundo_bonito'));
    $this->assertSame('hola_mundo_bonito', $this->s->toSnakeCase('holaMundoBonito'));
    $this->assertSame('hola-mundo-bonito', $this->s->toKebabCase('HolaMundoBonito'));
    $this->assertSame('Hola Mundo', $this->s->titleCase('hOLA mUNDO'));
    $this->assertSame('Hola mundo', $this->s->capitalize('hOLA mundo'));
    $this->assertSame('Hola mundo', $this->s->sentenceCase('HOLA MUNDO'));
  }

  // ── generateSlug() ──────────────────────────────────────

  public function test_generate_slug_minusculas_y_tildes(): void
  {
    $this->assertSame('cancion-edicion-2026', $this->s->generateSlug('  canción: ¡Edición 2026!  '));
    $this->assertSame('hola-mundo', $this->s->generateSlug('Hola   --  Mundo'));
  }

  // ── Limpieza y validación ───────────────────────────────

  public function test_clean_quita_espacios_extra_y_caracteres_de_control(): void
  {
    $this->assertSame('hola mundo', $this->s->clean("  hola \n\t  mundo\x07  "));
  }

  public function test_validaciones(): void
  {
    $this->assertTrue($this->s->isNumeric('123'));
    $this->assertFalse($this->s->isNumeric('12a'));
    $this->assertTrue($this->s->isValidEmail('cliente@navdyelstore.it'));
    $this->assertFalse($this->s->isValidEmail('no-es-un-email'));
    $this->assertTrue($this->s->isEmpty('   '));
    $this->assertFalse($this->s->isEmpty(' a '));
  }

  // ── Formatos ────────────────────────────────────────────

  public function test_format_bytes(): void
  {
    $this->assertSame('512 B', $this->s->formatBytes(512));
    $this->assertSame('1.5 KB', $this->s->formatBytes(1536));
    $this->assertSame('5 MB', $this->s->formatBytes(5 * 1024 * 1024));
  }

  public function test_format_currency(): void
  {
    $this->assertSame('$1,234.50', $this->s->formatCurrency(1234.5));
    $this->assertSame('S/ 1,234.6', $this->s->formatCurrency(1234.567, 'S/ ', 1));
  }

  // ── Texto ───────────────────────────────────────────────

  public function test_extract_keywords_ordena_por_frecuencia(): void
  {
    $text = 'php php php wordpress wordpress css de';

    $this->assertSame(['php', 'wordpress'], $this->s->extractKeywords($text, 3, 2));
  }

  public function test_utilidades_de_texto(): void
  {
    $this->assertSame('cba', $this->s->reverse('abc'));
    $this->assertSame(3, $this->s->wordCount('uno dos tres'));
    $this->assertSame(3, $this->s->charCount('a b c'));
  }
}