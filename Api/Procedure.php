<?php
namespace Kanboard\Plugin\Kin\Api;

use JsonRPC\Exception\AccessDeniedException;
use Pimple\Container;

final class Procedure
{
    public function __construct(private Container $container) {}

    public function getMyFollowUps(mixed $offset = 0): array
    {
        $book = $this->container['kinContacts'];
        if ($this->container['api']->getUsername() === 'jsonrpc' || !$book->owner()
            || !is_int($offset) || $offset < 0) {
            throw new AccessDeniedException();
        }
        return $book->people($book->today(), $offset);
    }
}
