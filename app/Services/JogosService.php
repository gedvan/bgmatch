<?php

namespace App\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use PHPHtmlParser\Dom;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;

class JogosService
{
  const LUDOPEDIA_URL = 'https://ludopedia.com.br';

  const BGG_URL = 'https://boardgamegeek.com';

  const BGG_API_URL = self::BGG_URL . '/xmlapi';

  const CATEGORIA_PESADO    = 'P';
  const CATEGORIA_MEDIO     = 'M';
  const CATEGORIA_LEVE      = 'L';
  const CATEGORIA_PARTY_INFANTIL  = 'Y';
  const CATEGORIA_EXPANSAO  = 'X';

  // Obsoleto
  const CATEGORIA_PARTY     = 'F';
  const CATEGORIA_INFANTIL  = 'I';

  /**
   * Jogos cadastrados a partir do BGG, fora da Ludopedia, têm slug "bgg-<id>"
   * e id 10.000.000 + id no BGG, acima dos ids da Ludopedia.
   */
  const PREFIXO_SLUG_BGG = 'bgg-';
  const OFFSET_ID_BGG = 10000000;

  public function __construct(
    protected ClientInterface $http = new Client()
  ) {}

  /**
   * @return array
   */
  public function getLista(): array
  {
    $rows = DB::table('jogos AS j')
      ->select(['j.*'])
      ->leftJoin('partidas AS p', 'p.id_jogo', '=', 'j.id')
      ->selectRaw('COUNT(p.id) AS num_partidas')
      ->selectRaw('MAX(p.data) AS ultima_partida')
      ->groupBy('j.id', 'j.nome', 'j.categoria', 'j.min', 'j.max', 'j.imagem', 'j.slug', 'j.id_base', 'j.coop',
        'j.editado', 'j.excluido', 'j.bgg_id', 'j.bgg_weight')
      //->orderByRaw('j.id_base NULLS FIRST')
      ->orderBy('j.nome')
      ->get();

    $jogos = [];
    foreach ($rows as $row) {
      $jogos[$row->id] = $row;
    }

    return array_values($jogos);
  }

  public function getById($id)
  {
    return DB::table('jogos as j')
      ->select()
      ->find($id);
  }

  public function update($id, array $fields)
  {
    // Basic validation.
    if (isset($fields['categoria']) && !self::categoriaValida($fields['categoria'])) {
      throw new \Exception('Categoria inválida: ' . $fields['categoria']);
    }
    foreach (['coop', 'excluido', 'editado'] as $bool_col) {
      if (isset($fields[$bool_col])) {
        $fields[$bool_col] = (bool) $fields[$bool_col];
      }
    }
    if (isset($fields['bgg_id'])) {
      $fields['bgg_id'] = intval($fields['bgg_id']) ?: null;
    }
    if (isset($fields['bgg_weight'])) {
      $fields['bgg_weight'] = self::normalizaPeso($fields['bgg_weight']);
    }

    return DB::table('jogos')->where('id', $id)->update($fields);
  }

  /**
   * Peso do BGG limitado a 0..5 com duas casas; vazio ou zero vira null.
   */
  protected static function normalizaPeso($peso): ?string
  {
    if (!$peso) {
      return null;
    }
    return number_format(min(5, max(0, round((float) $peso, 2))), 2);
  }

  /**
   * Cadastra um jogo com dados do BGG, para quando ele não pode vir da
   * Ludopedia.
   *
   * @param array $dados nome, categoria e bgg_id obrigatórios; min, max,
   *   imagem, id_base, coop e bgg_weight opcionais.
   *
   * @return object O jogo cadastrado.
   *
   * @throws \InvalidArgumentException Dado inválido ou jogo já cadastrado.
   */
  public function cadastraDoBgg(array $dados): object
  {
    $bggId = intval($dados['bgg_id'] ?? 0);
    if ($bggId <= 0) {
      throw new \InvalidArgumentException('Informe o bgg_id.');
    }
    $nome = trim((string) ($dados['nome'] ?? ''));
    if ($nome === '') {
      throw new \InvalidArgumentException('Informe o nome do jogo.');
    }
    $categoria = $dados['categoria'] ?? '';
    if (!self::categoriaValida($categoria)) {
      throw new \InvalidArgumentException('Categoria inválida: ' . $categoria);
    }
    $existente = DB::table('jogos')->where('bgg_id', $bggId)->first(['id', 'nome']);
    if ($existente) {
      throw new \InvalidArgumentException("{$existente->nome} já está cadastrado com o bgg_id $bggId (id {$existente->id}).");
    }
    $idBase = isset($dados['id_base']) ? intval($dados['id_base']) : null;
    if ($idBase && !DB::table('jogos')->where('id', $idBase)->exists()) {
      throw new \InvalidArgumentException("Jogo base $idBase não encontrado.");
    }

    $id = self::OFFSET_ID_BGG + $bggId;
    $this->insere([
      'id' => $id,
      'nome' => $nome,
      'categoria' => $categoria,
      'min' => isset($dados['min']) ? intval($dados['min']) : null,
      'max' => isset($dados['max']) ? intval($dados['max']) : null,
      'imagem' => (string) ($dados['imagem'] ?? ''),
      'slug' => self::PREFIXO_SLUG_BGG . $bggId,
      'id_base' => $idBase ?: null,
      'coop' => (bool) ($dados['coop'] ?? false),
      'editado' => true,
      'excluido' => false,
      'bgg_id' => $bggId,
      'bgg_weight' => self::normalizaPeso($dados['bgg_weight'] ?? null),
    ]);

    return $this->getById($id);
  }

  public function insere($jogo)
  {
    DB::table('jogos')->insert($jogo);
  }

  public static function categoriaValida($categoria) {
    return in_array($categoria,
      [
        self::CATEGORIA_PESADO,
        self::CATEGORIA_MEDIO,
        self::CATEGORIA_LEVE,
        self::CATEGORIA_EXPANSAO,
        self::CATEGORIA_PARTY_INFANTIL,
      ]
    );
  }

  /**
   * Consulta as informações de um jogo específico na Ludopedia.
   *
   * @param string $slug
   *
   * @return array
   *
   * @throws \Exception
   */
  public function getInfoLudopedia(string $slug): array
  {
    $urlJogo = self::LUDOPEDIA_URL.'/jogo/'.$slug;
    $jogo = [];

    try {
      $dom = new Dom();
      $dom->loadFromUrl($urlJogo);

      // Informações básicas

      $jogo['id'] = (int)$dom->find('#id_jogo', 0)->getAttribute('value');
      $jogo['nome'] = $dom->find('#nm_jogo', 0)->getAttribute('value');
      $jogo['imagem'] = $dom->find('#img-capa', 0)->getAttribute('src');
      $jogo['slug'] = $slug;

      // Número de jogadores

      $jogadores = $dom->find('#page-content .jogo-top-main ul.list-inline li', 2)->text;

      if (preg_match('/(\d+) a (\d+) jogadores/', $jogadores, $m)) {
        $jogo['min'] = $m[1];
        $jogo['max'] = $m[2];
      } elseif (preg_match('/(\d+) jogador(es)?/', $jogadores, $m)) {
        $jogo['min'] = $m[1];
        $jogo['max'] = $m[1];
      }

      // Categoria / Expansão

      $linkExpansao = $dom->find('#page-content .jogo-top-main > h5 a', 0);
      if ($linkExpansao) {
        $slugExpansao = array_slice(explode('/', $linkExpansao->getAttribute('href')), -1)[0];
        $idJogoBase = DB::table('jogos')->where('slug', $slugExpansao)->value('id');

        $jogo['categoria'] = self::CATEGORIA_EXPANSAO;
        $jogo['id_base'] = $idJogoBase;
      } else {
        $boxInfo = $dom->find('#bloco-descricao-sm .col-sm-3 .bg-gray-light', 0);

        // Mecânica: Cooperativo ou Jogo em Equipe
        if ($boxInfo->find('a[href$="mecanica/20"]', 0) || $boxInfo->find('a[href$="mecanica/37"]', 0)) {
          $jogo['coop'] = true;
        } else {
          $jogo['coop'] = false;
        }

        if ($boxInfo->find('a[href$="dominio/6"]', 0)) { // Domínio: Jogos Infantis
          $jogo['categoria'] = self::CATEGORIA_PARTY_INFANTIL;
        } elseif ($boxInfo->find('a[href$="categoria/113"]', 0)) { // Categoria: Jogos Festivos
          $jogo['categoria'] = self::CATEGORIA_PARTY_INFANTIL;
        } elseif ($boxInfo->find('a[href$="dominio/9"]', 0)) { // Domínio: Jogos Expert
          $jogo['categoria'] = self::CATEGORIA_PESADO;
        } else {
          $duracao = trim($dom->find('#page-content .jogo-top-main > ul.list-inline li', 1)->text);
          if (preg_match('/^(\d+) min/', $duracao, $m) && $m[1] < 60) {
            $jogo['categoria'] = self::CATEGORIA_LEVE;
          } else {
            $jogo['categoria'] = self::CATEGORIA_MEDIO;
          }
        }
      }
    }
    catch (\Throwable $e) {
      throw new \Exception('Erro ao acessar a Ludopedia', 0, $e);
    }

    return $jogo;
  }

  /**
   * Pesquisa os jogos na Ludopedia a partir de uma string.
   *
   * @param string $termo
   * @return array
   * @throws \Exception
   */
  public function pesquisarJogosLudopedia(string $termo): array
  {
    $cadastrados = DB::table('jogos')->pluck('id')->all();
    $jogos = [];

    try {
      $urlPesquisa = self::LUDOPEDIA_URL . '/search_jogo?search=' . $termo;
      $dom = new Dom();
      $dom->loadFromUrl($urlPesquisa);

      $results = $dom->find('.main-panel-body .media.bord-btm.pad-btm');
      if ($results->count()) {
        foreach ($results as $result) {
          $image = $result->find('img.img-capa', 0)->getAttribute('src');
          $id = preg_match('|ludopedia-capas/(\d+)_s\.jpg|', $image, $m) ? $m[1] : NULL;
          $link = $result->find('a.full-link', 0);
          $jogos[] = [
            'id' => $id,
            'link' => $link->getAttribute('href'),
            'slug' => explode('/', $link->getAttribute('href'))[4],
            'title' => trim($link->find('h4')->text),
            'image' => $image,
            'cadastrado' => in_array($id, $cadastrados),
          ];
        }
      }
    }
    catch (\Throwable $e) {
      throw new \Exception('Erro ao acessar a Ludopedia', 0, $e);
    }

    return $jogos;
  }

  /**
   * Consulta a lista completa dos jogos de cada usuário do grupo na Ludopedia.
   *
   * @return array  Array com os slugs dos jogos
   *
   * @throws \Exception  Alguma página não pôde ser lida ou nenhum jogo foi encontrado.
   */
  public function getListaJogosLudopedia(): array
  {
    $usuarios = DB::table('jogadores')->pluck('user_ludo');
    $jogos = [];

    try {
      $dom = new Dom();

      foreach (['base', 'expansao'] as $tipo) {
        foreach ($usuarios as $usuario) {
          $pagina = 1;
          while ($pagina) {
            $url = self::LUDOPEDIA_URL . "/colecao?usuario=$usuario&tipo_jogo=$tipo";
            if ($pagina > 1) {
              $url .= "&pagina=$pagina";
            }

            $this->carregaPaginaColecao($dom, $url);
            $links = $dom->find('#page-content .panel-body .media .media-heading a');
            foreach ($links as $link) {
              $urlJogo = $link->getAttribute('href');
              $jogos[] = array_slice(explode('/', $urlJogo), -1)[0];
            }

            $pagina = false;
            if ($pagination = $dom->find('#page-content ul.pagination li.active', 0)) {
              $nextPageUrl = $pagination->nextSibling()->find('a', 0)->getAttribute('href');

              if (preg_match('/pagina=(\d+)/', $nextPageUrl, $matches)) {
                $pagina = (int)$matches[1];
              }
            }
          }
        }
      }
      if (!$jogos) {
        throw new \RuntimeException('Nenhum jogo encontrado nas coleções do grupo.');
      }
      $jogos = array_unique($jogos);
      sort($jogos);
    }
    catch (\Throwable $e) {
      throw new \Exception('Erro ao acessar a Ludopedia', 0, $e);
    }

    return $jogos;
  }

  /**
   * Carrega uma página de coleção da Ludopedia. Resposta de erro ou página sem
   * o conteúdo esperado não pode passar por coleção vazia.
   *
   * @throws \RuntimeException
   * @throws ClientExceptionInterface
   */
  protected function carregaPaginaColecao(Dom $dom, string $url): void
  {
    $resposta = $this->http->sendRequest(new Request('GET', $url));
    if ($resposta->getStatusCode() !== 200) {
      throw new \RuntimeException('A Ludopedia respondeu com status ' . $resposta->getStatusCode() . '.');
    }

    $dom->loadStr((string) $resposta->getBody());
    if (!$dom->find('#page-content', 0)) {
      throw new \RuntimeException('A Ludopedia não devolveu a página da coleção.');
    }
  }

  /**
   * Atualiza todos os jogos do banco com base nas informações da Ludopedia.
   *
   * @throws \Exception  A lista da Ludopedia não pôde ser lida; o banco não é alterado.
   */
  public function atualizaDaLudopedia()
  {
    // Jogos cadastrados pelo BGG não estão na Ludopedia e ficam fora da sincronização.
    $jogosLocal = DB::table('jogos')
      ->where('slug', 'not like', self::PREFIXO_SLUG_BGG . '%')
      ->orderBy('slug')
      ->pluck('slug')
      ->toArray();

    $jogosLudopedia = $this->getListaJogosLudopedia();

    // Insere novos jogos cadastrados na coleção na Ludopedia, mas ainda não estão no banco local
    $novos = array_diff($jogosLudopedia, $jogosLocal);
    foreach ($novos as $slug) {
      try {
        $jogo = $this->getInfoLudopedia($slug);
        $this->insere($jogo);
      }
      catch (\Exception $e) {
        continue;
      }
    }

    // Marca como excluídos os jogos que estão no banco local, mas não vieram na lista da Ludopedia
    $excluidos  = array_diff($jogosLocal, $jogosLudopedia);
    foreach ($excluidos as $slug) {
      DB::table('jogos')
        ->where(['slug' => $slug, 'excluido' => false])
        ->update(['excluido' => true]);
    }

    // Certifica-se que os demais jogos que vieram não estão marcados como excluídos no banco local
    $existentes = array_intersect($jogosLocal, $jogosLudopedia);
    foreach ($existentes as $slug) {
      DB::table('jogos')
        ->where(['slug' => $slug, 'excluido' => true])
        ->update(['excluido' => false]);
    }
  }

  /**
   * Consulta o ID de um jogo no BGG.
   *
   * @param int|object $jogo
   * @return int|NULL
   * @throws \Exception
   */
  public function fetchBggId(int|object $jogo): int|NULL {
    if (is_int($jogo)) {
      $jogo = $this->getById($jogo);
    }
    $url  = self::BGG_URL . '/geeksearch.php?action=search&objecttype=boardgame&q=' . urlencode($jogo->nome);

    try {
      $dom = new Dom();
      $dom->loadFromUrl($url);

      $link = $dom->find('#collectionitems tr')[1]
        ?->find('.collection_objectname')[0]
        ?->find('a.primary')[0];

      if ($link && mb_strtolower(trim($link->text)) == mb_strtolower($jogo->nome)) {
        if (preg_match('|/boardgame/(\d+)|', $link->getAttribute('href'), $m)) {
          return (int) $m[1];
        }
      }
    }
    catch (\Throwable $e) {
      throw new \Exception('Erro ao acessar o BoardGameGeek', 0, $e);
    }

    return NULL;
  }

  public function fetchBggWeight(int $bgg_id): float|NULL {
    $url = self::BGG_API_URL . '/boardgame/' . $bgg_id . '?stats=1';
    try {
      $xml = new \SimpleXMLElement($url, 0, TRUE);
      $weight = $xml->xpath('/boardgames/boardgame/statistics/ratings/averageweight')[0]->__toString();
      if ($weight) {
        return round((float) $weight, 2);
      }
    }
    catch (\Throwable $e) {
      throw new \Exception('Erro ao acessar o BoardGameGeek', 0, $e);
    }

    return NULL;
  }

}
