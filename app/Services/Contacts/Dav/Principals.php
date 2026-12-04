<?php

namespace App\Services\Contacts\Dav;

use Sabre\DAV\PropPatch;
use Sabre\DAVACL\PrincipalBackend\AbstractBackend;

/** F147: only the signed-in team member exists as a principal. */
class Principals extends AbstractBackend
{
    public function __construct(private string $name) {}

    private function me(): array
    {
        return ['uri' => 'principals/'.$this->name, '{DAV:}displayname' => $this->name];
    }

    public function getPrincipalsByPrefix($prefixPath)
    {
        return $prefixPath === 'principals' ? [$this->me()] : [];
    }

    public function getPrincipalByPath($path)
    {
        return $path === 'principals/'.$this->name ? $this->me() : null;
    }

    public function updatePrincipal($path, PropPatch $propPatch) {}

    public function searchPrincipals($prefixPath, array $searchProperties, $test = 'allof')
    {
        return [];
    }

    public function getGroupMemberSet($principal)
    {
        return [];
    }

    public function getGroupMembership($principal)
    {
        return [];
    }

    public function setGroupMemberSet($principal, array $members) {}
}
