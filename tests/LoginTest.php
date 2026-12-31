<?php

use Illuminate\Support\Facades\DB;

class LoginTest extends TestCase
{
  protected function setUp(): void
  {
    parent::setUp();

    require_once __DIR__ . '/../database/migrations/2021_01_18_122521_tabela_usuarios.php';
    (new TabelaUsuarios())->up();
  }

  public function testEntraComSenhaNoFormatoNovo()
  {
    $this->criaUsuario(password_hash('segredo', PASSWORD_DEFAULT));

    $this->login('ana', 'segredo');

    $this->assertLoginAceito();
  }

  public function testNaoRegravaSenhaQueJaEstaNoFormatoAtual()
  {
    $hash = password_hash('segredo', PASSWORD_DEFAULT);
    $this->criaUsuario($hash);

    $this->login('ana', 'segredo');

    $this->assertSame($hash, $this->senhaGravada());
  }

  public function testContaEmMd5EntraETemASenhaConvertida()
  {
    $this->criaUsuario(md5('segredo'));

    $this->login('ana', 'segredo');

    $this->assertLoginAceito();
    $this->assertNotSame(md5('segredo'), $this->senhaGravada());
    $this->assertTrue(password_verify('segredo', $this->senhaGravada()));
  }

  public function testContaConvertidaContinuaEntrandoComAMesmaSenha()
  {
    $this->criaUsuario(md5('segredo'));

    $this->login('ana', 'segredo');
    $this->login('ana', 'segredo');

    $this->assertLoginAceito();
  }

  public function testSenhaErradaNaoEntraNemConverteAContaEmMd5()
  {
    $this->criaUsuario(md5('segredo'));

    $this->login('ana', 'errada');

    $this->assertLoginRecusado();
    $this->assertSame(md5('segredo'), $this->senhaGravada());
  }

  public function testHashMd5NaoServeComoSenha()
  {
    $this->criaUsuario(md5('segredo'));

    $this->login('ana', md5('segredo'));

    $this->assertLoginRecusado();
  }

  public function testSenhaErradaNoFormatoNovoNaoEntra()
  {
    $this->criaUsuario(password_hash('segredo', PASSWORD_DEFAULT));

    $this->login('ana', 'errada');

    $this->assertLoginRecusado();
  }

  public function testUsuarioInexistenteNaoEntra()
  {
    $this->login('ninguem', 'segredo');

    $this->assertLoginRecusado();
  }

  public function testLoginSemSenhaERecusado()
  {
    $this->criaUsuario(password_hash('segredo', PASSWORD_DEFAULT));

    $this->json('POST', '/api/login', ['usuario' => 'ana']);

    $this->assertLoginRecusado();
  }

  private function criaUsuario(string $senha): void
  {
    DB::table('usuarios')->insert(['usuario' => 'ana', 'senha' => $senha]);
  }

  private function senhaGravada(): string
  {
    return DB::table('usuarios')->where('usuario', 'ana')->value('senha');
  }

  private function login(string $usuario, string $senha): void
  {
    $this->json('POST', '/api/login', ['usuario' => $usuario, 'senha' => $senha]);
  }

  private function assertLoginAceito(): void
  {
    $this->assertResponseStatus(200);
    $token = $this->response->getData()->token;
    $this->get('/api/userinfo', ['Authorization' => "Bearer $token"]);
    $this->assertResponseStatus(200);
    $this->assertSame('ana', $this->response->getData()->user->usuario);
  }

  private function assertLoginRecusado(): void
  {
    $this->assertResponseStatus(401);
    $this->seeJsonEquals(['token' => '', 'error' => 'Usuário ou senha incorretos']);
  }
}
