<?php

namespace App\Services\Contacts\Dav;

use App\Services\Contacts\DawatContacts;
use Sabre\CardDAV\Backend\AbstractBackend;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\PropPatch;

/** F147: one read-only address book, "দাওয়াত", the same for every team member. */
class CardBackend extends AbstractBackend
{
    public const BOOK = 'dawat';

    public function __construct(private DawatContacts $contacts) {}

    public function getAddressBooksForUser($principalUri)
    {
        return [[
            'id' => self::BOOK,
            'uri' => self::BOOK,
            'principaluri' => $principalUri,
            '{DAV:}displayname' => 'দাওয়াত',
            '{urn:ietf:params:xml:ns:carddav}addressbook-description' => 'দাওয়াতের সবাই — গৃহিণী, গ্রাহক, এলাকা ম্যানেজার, টিম',
            '{http://calendarserver.org/ns/}getctag' => $this->contacts->version(),
        ]];
    }

    public function getCards($addressbookId)
    {
        return array_values(array_map(fn ($c) => $this->row($c, false), $this->contacts->all()));
    }

    public function getCard($addressBookId, $cardUri)
    {
        $uid = substr($cardUri, 0, -4);
        $c = $this->contacts->all()[$uid] ?? null;

        return $c ? $this->row($c, true) : false;
    }

    public function getMultipleCards($addressBookId, array $uris)
    {
        return array_values(array_filter(array_map(fn ($uri) => $this->getCard($addressBookId, $uri), $uris)));
    }

    private function row(array $c, bool $withData): array
    {
        $data = $this->contacts->vcard($c);

        return array_filter([
            'uri' => $c['uid'].'.vcf',
            'etag' => '"'.md5($data).'"',
            'lastmodified' => $c['rev'],
            'size' => strlen($data),
            'carddata' => $withData ? $data : null,
        ], fn ($v) => $v !== null);
    }

    public function updateAddressBook($addressBookId, PropPatch $propPatch)
    {
        throw new Forbidden('দাওয়াতের কন্টাক্ট শুধু পড়া যায়।');
    }

    public function createAddressBook($principalUri, $url, array $properties)
    {
        throw new Forbidden('দাওয়াতের কন্টাক্ট শুধু পড়া যায়।');
    }

    public function deleteAddressBook($addressBookId)
    {
        throw new Forbidden('দাওয়াতের কন্টাক্ট শুধু পড়া যায়।');
    }

    public function createCard($addressBookId, $cardUri, $cardData)
    {
        throw new Forbidden('দাওয়াতের কন্টাক্ট শুধু পড়া যায়।');
    }

    public function updateCard($addressBookId, $cardUri, $cardData)
    {
        throw new Forbidden('দাওয়াতের কন্টাক্ট শুধু পড়া যায়।');
    }

    public function deleteCard($addressBookId, $cardUri)
    {
        throw new Forbidden('দাওয়াতের কন্টাক্ট শুধু পড়া যায়।');
    }
}
