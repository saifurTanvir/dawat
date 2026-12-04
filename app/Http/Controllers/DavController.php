<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Contacts\Dav\CaptureSapi;
use App\Services\Contacts\Dav\CardBackend;
use App\Services\Contacts\Dav\Principals;
use App\Services\Contacts\DawatContacts;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Sabre\CardDAV\AddressBookRoot;
use Sabre\CardDAV\Plugin as CardDavPlugin;
use Sabre\DAV\Auth\Backend\BasicCallBack;
use Sabre\DAV\Auth\Plugin as AuthPlugin;
use Sabre\DAV\Server;
use Sabre\DAVACL\Plugin as AclPlugin;
use Sabre\DAVACL\PrincipalCollection;
use Sabre\HTTP\Request as DavRequest;

/**
 * F147: the team's phones read "দাওয়াত" contacts from /dav/ (CardDAV, read-only).
 * Username: the team member's phone; password: the contacts password from admin → "ফোনে কন্টাক্ট".
 */
class DavController extends Controller
{
    public function __invoke(Request $request, DawatContacts $contacts): Response
    {
        $user = $this->user($request);
        $name = $user?->phone ?? 'nobody';

        $principals = new Principals($name);
        $server = new Server([
            new PrincipalCollection($principals),
            new AddressBookRoot($principals, new CardBackend($contacts)),
        ], new CaptureSapi);
        $server->setBaseUri('/dav/');
        $server->addPlugin(new AuthPlugin(new BasicCallBack(fn () => $user !== null)));
        $acl = new AclPlugin;
        $acl->allowUnauthenticatedAccess = false;
        $server->addPlugin($acl);
        $server->addPlugin(new CardDavPlugin);

        $server->httpRequest = new DavRequest(
            $request->getMethod(),
            $request->getRequestUri(),
            collect($request->headers->all())->map(fn ($v) => $v)->all(),
            $request->getContent(),
        );

        CaptureSapi::$response = null;
        $server->start();
        $out = CaptureSapi::$response;

        $body = $out->getBodyAsString();

        return new Response($body, $out->getStatus(), collect($out->getHeaders())->map(fn ($v) => implode(', ', $v))->all());
    }

    /** A team member (admin or staff, not blocked) with the right contacts password. */
    private function user(Request $request): ?User
    {
        $phone = PhoneNumber::normalize((string) $request->getUser());
        $password = (string) $request->getPassword();
        if (! $phone || $password === '') {
            return null;
        }

        $user = User::where('phone', $phone)->whereNotNull('contacts_token')->first();

        return $user && $user->isTeam() && ! $user->isBlocked() && hash_equals($user->contacts_token, hash('sha256', $password))
            ? $user
            : null;
    }
}
