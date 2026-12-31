<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Firebase\JWT\JWT;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuthController extends Controller
{
  public function login(Request $request)
  {
    $usuario = $request->get('usuario');
    $senha   = $request->get('senha');

    $user = DB::table('usuarios')->where('usuario', $usuario)->first();
    if ($this->senhaConfere($senha, $user->senha ?? null)) {
      $this->atualizaFormatoSenha($user, $senha);
      return new JsonResponse(['token' => $this->generateJwt($user)]);
    }

    return new JsonResponse(['token' => '', 'error' => 'Usuário ou senha incorretos'], 401);
  }

  /**
   * Confere a senha com o valor gravado, que nas contas antigas ainda é um MD5.
   */
  protected function senhaConfere($senha, ?string $gravada): bool
  {
    if (!is_string($senha)) {
      return false;
    }
    if ($gravada === null) {
      // Gasta o mesmo tempo de uma conta existente, para a demora da resposta
      // não revelar quais usuários existem.
      password_hash('', PASSWORD_DEFAULT);
      return false;
    }
    return password_verify($senha, $gravada) || hash_equals($gravada, md5($senha));
  }

  /**
   * Regrava a senha se ela ainda estiver em MD5 ou em um formato já superado.
   */
  protected function atualizaFormatoSenha($user, string $senha): void
  {
    if (!password_needs_rehash($user->senha, PASSWORD_DEFAULT)) {
      return;
    }
    // A condição na senha antiga evita desfazer uma troca feita ao mesmo tempo.
    DB::table('usuarios')
      ->where(['id' => $user->id, 'senha' => $user->senha])
      ->update(['senha' => password_hash($senha, PASSWORD_DEFAULT)]);
  }

  protected function generateJwt($user)
  {
    $payload = [
      'iss' => "lumen-jwt", // Issuer of the token
      'sub' => $user->id, // Subject of the token
      'iat' => time(), // Time when JWT was issued.
      'exp' => time() + 60 * 60 * 2 // Expiration time: 2h
    ];
    return JWT::encode($payload, env('JWT_SECRET'), env('JWT_ALG'));
  }

  public function userInfo(Request $request)
  {
    $user = $request->get('user');

    // Se faltar menos de 30 minutos para o JWT expirar, gera um novo.
    $jwt = $request->get('jwt');
    $timeToExpire = $jwt->exp - time();
    if ($timeToExpire < (30 * 60)) {
      $token = $this->generateJwt($user);
    }

    return new JsonResponse([
      'user' => $user,
      'token' => $token ?? '',
    ]);
  }
}
