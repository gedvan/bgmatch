<?php

use App\Services\JogosService;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Http\Message\RequestInterface;

/**
 * Atualização do acervo com a Ludopedia simulada: nenhum teste acessa a rede.
 */
class AtualizaAcervoTest extends TestCase
{
  /** Respostas por "usuario/tipo/pagina"; o que não está aqui é coleção vazia. */
  private array $respostas = [];

  protected function setUp(): void
  {
    parent::setUp();

    $this->criaTabelas();
    DB::table('jogadores')->insert([
      ['nome' => 'Ana', 'user_ludo' => 'ana'],
      ['nome' => 'Beto', 'user_ludo' => 'beto'],
    ]);
    $this->criaJogo(1, 'catan');
    $this->criaJogo(2, 'azul');
    $this->criaJogo(3, 'vendido', excluido: true);
    $this->criaJogo(10000013, 'bgg-13');

    $http = new Client(['handler' => fn (RequestInterface $r) => Create::promiseFor($this->responde($r))]);
    $this->app->bind(JogosService::class, fn () => new JogosService($http));
  }

  public function testListaCompletaAtualizaAsMarcasDeExcluido()
  {
    $this->respostas['ana/base/1'] = $this->colecao(['catan'], proxima: 2);
    $this->respostas['ana/base/2'] = $this->colecao(['vendido']);

    $this->atualiza();

    $this->assertResponseStatus(200);
    $this->assertSame(['azul'], $this->excluidos());
  }

  public function testAcessoRecusadoNaoMudaOAcervo()
  {
    foreach (['ana', 'beto'] as $usuario) {
      foreach (['base', 'expansao'] as $tipo) {
        $this->respostas["$usuario/$tipo/1"] = new Response(403, [], '<html><body>Forbidden</body></html>');
      }
    }

    $this->atualiza();

    $this->assertAcervoIntacto();
  }

  public function testListaVaziaNaoMudaOAcervo()
  {
    $this->atualiza();

    $this->assertAcervoIntacto();
  }

  public function testRecusaNoMeioDaConsultaNaoMudaOAcervo()
  {
    $this->respostas['ana/base/1'] = $this->colecao(['catan'], proxima: 2);
    $this->respostas['ana/base/2'] = new Response(403, [], $this->html(''));

    $this->atualiza();

    $this->assertAcervoIntacto();
  }

  public function testPaginaQueNaoEDaColecaoNaoMudaOAcervo()
  {
    $this->respostas['ana/base/1'] = $this->colecao(['catan']);
    $this->respostas['beto/base/1'] = new Response(200, [], '<html><body>Verificando o navegador</body></html>');

    $this->atualiza();

    $this->assertAcervoIntacto();
  }

  /** As migrations não rodam em SQLite; aqui estão só as colunas que a atualização e a lista usam. */
  private function criaTabelas(): void
  {
    Schema::create('jogadores', function (Blueprint $table) {
      $table->increments('id');
      $table->string('nome');
      $table->string('user_ludo')->unique();
    });
    Schema::create('jogos', function (Blueprint $table) {
      $table->unsignedBigInteger('id')->primary();
      $table->string('nome');
      $table->char('categoria', 1);
      $table->unsignedTinyInteger('min')->nullable();
      $table->unsignedTinyInteger('max')->nullable();
      $table->string('imagem');
      $table->string('slug');
      $table->unsignedBigInteger('id_base')->nullable();
      $table->boolean('coop')->default(false);
      $table->boolean('editado')->default(false);
      $table->boolean('excluido')->default(false);
      $table->bigInteger('bgg_id')->nullable();
      $table->decimal('bgg_weight', 3, 2)->nullable();
    });
    Schema::create('partidas', function (Blueprint $table) {
      $table->increments('id');
      $table->unsignedBigInteger('id_jogo');
      $table->date('data');
    });
  }

  private function atualiza(): void
  {
    $this->withoutMiddleware();
    $this->json('POST', '/api/jogos/atualiza');
  }

  private function assertAcervoIntacto(): void
  {
    $this->assertSame(['vendido'], $this->excluidos());
    $this->assertResponseStatus(500);
  }

  private function excluidos(): array
  {
    return DB::table('jogos')->where('excluido', true)->orderBy('slug')->pluck('slug')->all();
  }

  private function criaJogo(int $id, string $slug, bool $excluido = false): void
  {
    DB::table('jogos')->insert([
      'id' => $id, 'nome' => $slug, 'categoria' => 'M', 'imagem' => '', 'slug' => $slug, 'excluido' => $excluido,
    ]);
  }

  private function responde(RequestInterface $request): Response
  {
    parse_str($request->getUri()->getQuery(), $q);
    $chave = "{$q['usuario']}/{$q['tipo_jogo']}/" . ($q['pagina'] ?? 1);

    return $this->respostas[$chave] ?? $this->colecao([]);
  }

  private function colecao(array $slugs, ?int $proxima = null): Response
  {
    $itens = '';
    foreach ($slugs as $slug) {
      $itens .= "<div class=\"media\"><h4 class=\"media-heading\"><a href=\"https://ludopedia.com.br/jogo/$slug\">$slug</a></h4></div>";
    }
    $paginacao = $proxima
      ? "<ul class=\"pagination\"><li class=\"active\"><a href=\"#\">1</a></li><li><a href=\"/colecao?pagina=$proxima\">$proxima</a></li></ul>"
      : '';

    return new Response(200, [], $this->html("<div class=\"panel-body\">$itens</div>$paginacao"));
  }

  private function html(string $conteudo): string
  {
    return "<html><body><div id=\"page-content\">$conteudo</div></body></html>";
  }
}
