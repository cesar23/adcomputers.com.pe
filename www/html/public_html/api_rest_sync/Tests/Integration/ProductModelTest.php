<?php

namespace Tests\Integration;

use Config\Tables;
use Models\ProductModel;

class ProductModelTest extends DatabaseTestCase
{
	/** @var ProductModel */
	private $model;

	protected function setUp(): void
	{
		parent::setUp();
		$this->model = new ProductModel();

		foreach ([10 => ['Laptop', 'A1'], 11 => ['Mouse', 'B2']] as $id => [$nombre, $sku]) {
			$this->insertar(Tables::WP_POSTS, ['ID' => $id, 'post_title' => $nombre, 'post_type' => 'product']);
			$this->insertar(Tables::WP_PRODUCT_LOOKUP, [
				'product_id' => $id, 'stock_quantity' => 5, 'stock_status' => 'instock', 'min_price' => 20, 'max_price' => 20,
			]);
			foreach (['_sku' => $sku, '_stock' => '5', '_stock_status' => 'instock', '_price' => '20', '_regular_price' => '20'] as $k => $v) {
				$this->insertar(Tables::WP_POSTMETA, ['post_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
			}
		}
	}

	private function meta(int $id, string $key)
	{
		return $this->valor('SELECT meta_value FROM ' . Tables::WP_POSTMETA . ' WHERE post_id = ? AND meta_key = ?', [$id, $key]);
	}

	public function testActualizaElStockSoloDeEseProducto(): void
	{
		$this->assertFalse($this->model->updateProductStockModel('8', 'A1', '10')['error']);

		$this->assertSame('8', $this->meta(10, '_stock'));
		$this->assertSame('instock', $this->meta(10, '_stock_status'));
		$this->assertEquals(8, $this->valor('SELECT stock_quantity FROM ' . Tables::WP_PRODUCT_LOOKUP . ' WHERE product_id = 10'));
		$this->assertSame('5', $this->meta(11, '_stock'));
	}

	public function testStockCeroONegativoQuedaAgotado(): void
	{
		foreach (['0', '-2'] as $stock) {
			$this->model->updateProductStockModel($stock, 'A1', '10');
			$this->assertSame('outofstock', $this->meta(10, '_stock_status'), "stock $stock");
		}
	}

	public function testCreaElStockSiElProductoNoLoTenia(): void
	{
		$this->db->exec('DELETE FROM ' . Tables::WP_POSTMETA . " WHERE post_id = 10 AND meta_key = '_stock'");

		$this->assertFalse($this->model->updateProductStockModel('3', 'A1', '10')['error']);
		$this->assertSame('3', $this->meta(10, '_stock'));
	}

	public function testActualizaElPrecio(): void
	{
		$this->assertFalse($this->model->updateProductPrecioModel('88.5', 'A1', '10')['error']);

		$this->assertSame('88.5', $this->meta(10, '_price'));
		$this->assertSame('88.5', $this->meta(10, '_regular_price'));
		$this->assertEquals(88.5, $this->valor('SELECT max_price FROM ' . Tables::WP_PRODUCT_LOOKUP . ' WHERE product_id = 10'));
		$this->assertSame('20', $this->meta(11, '_price'));
	}

	public function testActualizaElNombreConComillas(): void
	{
		$nombre = 'Monitor 24" d\'Or; DROP TABLE wp_posts';
		$this->model->updateProductNombreModel($nombre, 'A1', '10');

		$this->assertSame($nombre, $this->valor('SELECT post_title FROM ' . Tables::WP_POSTS . ' WHERE ID = 10'));
		$this->assertSame('Mouse', $this->valor('SELECT post_title FROM ' . Tables::WP_POSTS . ' WHERE ID = 11'));
	}

	public function testBuscarPorSkuNoPermiteInyeccion(): void
	{
		$this->assertCount(1, $this->model->getPost('A1')->fetchAll());
		$this->assertCount(0, $this->model->getPost("x' OR '1'='1")->fetchAll());
	}

	public function testBuscarPorIdNoPermiteInyeccion(): void
	{
		$this->assertCount(1, $this->model->getProductMeta('10')->fetchAll());
		$this->assertCount(0, $this->model->getProductMeta('0 OR 1=1')->fetchAll());
	}
}
