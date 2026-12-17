<?php

namespace Tests\Unit;

use InvalidArgumentException;
use Libs\InputFilter;
use PHPUnit\Framework\TestCase;

class InputFilterTest extends TestCase
{
    /** Comprueba que el filtro rechaza cada uno de los valores. */
    private function assertRechaza(string $metodo, array $valores): void
    {
        foreach ($valores as $valor) {
            try {
                InputFilter::$metodo($valor, 'campo');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('campo', $e->getMessage());
                continue;
            }
            $this->fail("$metodo() debio rechazar: " . var_export($valor, true));
        }
    }

    public function testIdConservaElTipoRecibido(): void
    {
        $this->assertSame('1785', InputFilter::id('1785', 'campo'));
        $this->assertSame(1785, InputFilter::id(1785, 'campo'));
    }

    public function testIdRechazaInyeccionYValoresInvalidos(): void
    {
        $this->assertRechaza('id', ['10 OR 1=1', "10'; DROP TABLE wp_posts", '0', '-5', '1.5', '', "10\n", null, true, ['10']]);
    }

    public function testPrecio(): void
    {
        foreach (['0', '88.5', '17290.00'] as $precio) {
            $this->assertSame($precio, InputFilter::price($precio, 'campo'));
        }
        $this->assertRechaza('price', ['-1', '1,50', '1e5', 'abc', '', '5 OR 1=1']);
    }

    public function testStockAdmiteNegativos(): void
    {
        foreach (['-2', '0', '82'] as $stock) {
            $this->assertSame($stock, InputFilter::quantity($stock, 'campo'));
        }
        $this->assertRechaza('quantity', ['--1', '5;', '', null]);
    }

    public function testCodigo(): void
    {
        $this->assertSame('GV-RX9060/16', InputFilter::code('GV-RX9060/16', 'campo'));
        $this->assertRechaza('code', ["1' OR '1'='1", '1;--', '<b>', str_repeat('a', 51)]);
    }

    public function testTextoAceptaNombresRealesDeProducto(): void
    {
        $nombres = [
            'MONITOR 23.8" IPS, FHD (GARANTIA 12 MESES)',
            "Teclado Select d'Or",
            'Cable <1m & adaptador ñandú',
        ];
        foreach ($nombres as $nombre) {
            $this->assertSame($nombre, InputFilter::text($nombre, 'campo'));
        }
    }

    public function testTextoLimpiaSaltosDeLinea(): void
    {
        $this->assertSame('Laptop Pro', InputFilter::text("  Laptop\r\nPro ", 'campo'));
    }

    public function testTextoRechazaHtmlVacioYDemasiadoLargo(): void
    {
        $this->assertRechaza('text', ['<script>x</script>', '</b>', '< img src=x>', '   ', str_repeat('a', 256)]);
    }

    public function testRutaDeUrl(): void
    {
        $this->assertSame('blog/mi-articulo', InputFilter::urlPath('https://tienda.pe/blog/mi-articulo/', 'campo'));
        $this->assertSame('product/laptop', InputFilter::urlPath('/product/laptop', 'campo'));
        $this->assertSame('', InputFilter::urlPath('/', 'campo'));
    }

    public function testRutasNoPuedenSalirDeLaCarpeta(): void
    {
        $this->assertRechaza('urlPath', ['/../secreto', 'a/../../b', 'a\\b', '/x,y']);
        $this->assertRechaza('slug', ['../secreto', 'a/b', '..', '']);
        // parse_url() cambia los saltos de linea por "_": no llegan a la cabecera de purga
        $this->assertSame('x_y', InputFilter::urlPath("/x\ny", 'campo'));
    }

    public function testCuerpoJson(): void
    {
        $this->assertCount(1, InputFilter::jsonList('[{"post_id":"1"}]'));
        $this->assertSame([], InputFilter::jsonList('[]'));
        $this->assertSame('1', InputFilter::jsonObject('{"post_id":"1"}')->post_id);
    }

    public function testListaRechazaOtrosFormatos(): void
    {
        foreach (['{"a":1}', 'basura', '', 'null'] as $cuerpo) {
            try {
                InputFilter::jsonList($cuerpo);
            } catch (InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
                continue;
            }
            $this->fail("jsonList() debio rechazar: $cuerpo");
        }
    }

    public function testCampoObligatorio(): void
    {
        $this->assertSame('5', InputFilter::field((object)['stock_act' => '5'], 'stock_act'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Falta el campo stock_act');
        InputFilter::field((object)[], 'stock_act');
    }
}
