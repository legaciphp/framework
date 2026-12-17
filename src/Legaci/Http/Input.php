<?php

namespace Legaci\Http;

/**
 * Marks a class as a typed request body. A controller parameter typed with
 * an Input class receives it built from the request input and validated
 * against its constructor's types and rule attributes:
 *
 *     final class CreateUserInput implements Input
 *     {
 *         public function __construct(
 *             #[Length(max: 100)] public string $name,
 *             #[Email] public string $email,
 *             public Role $role = Role::Member,
 *         ) {
 *         }
 *     }
 *
 * Invalid input ends the request with a 422 response listing every error.
 */
interface Input
{
}
