<?php

namespace App\Domain\Helper;

use App\Domain\Service\ApiClientService;
use App\Security\Exception\ApiException;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class ApiHelper
{
    public function __construct(
        private readonly ApiClientService $api,
        private readonly HttpClientInterface $httpClient,
        private readonly ParameterBagInterface $params
    )
    {
    }

    public function get(string $endpoint, array $query = [], array $headers = []): array
    {
        $response = $this->api->request('GET', $endpoint, [
            'query' => $query,
            'headers' => $headers
        ]);
        if($response->getStatusCode() === 200) {
            $data = $response->toArray(false);
            return $data;
        }
        $this->throwFromResponse($response, $response->getStatusCode());
    }

    public function collection(string $endpoint, array $query = [], array $headers = []): array
    {
        $response = $this->api->request('GET', $endpoint, [
            'query' => $query,
            'headers' => $headers
        ]);
        if($response->getStatusCode() === 200) {
            $data = $response->toArray(false);
            return $data['member'] ?? $data['hydra:member'] ?? (array_is_list($data) ? $data : []);
        }
        $this->throwFromResponse($response, $response->getStatusCode());
    }

    /*
        - Toute la collection, page après page : pour les listes déroulantes. L'API plafonne une page
          à 'PAGE_MAX' lignes et TRONQUE en silence au-delà — 'itemsPerPage' => 200 rendait les 100
          premiers planteurs, et le 101e manquait à tous les formulaires.
    */
    public const PAGE_MAX = 100; // = 'pagination_maximum_items_per_page' de l'API

    /** @return list<array<string, mixed>> */
    public function all(string $endpoint, array $query = []): array
    {
        $items = [];
        $query['itemsPerPage'] = self::PAGE_MAX;

        for($numero = 1; ; $numero++) {
            $page = $this->page($endpoint, ['page' => $numero] + $query);
            $items = [...$items, ...$page['items']];

            if(count($page['items']) < self::PAGE_MAX || count($items) >= $page['total']) {
                return $items;
            }
        }
    }

    /*
        - TOUT LE RÉSULTAT, MAIS BORNÉ, ET QUI DIT OÙ IL S'ARRÊTE. 'all()' boucle jusqu'au bout :
          c'est ce qu'il faut pour une liste déroulante de planteurs, dont on connaît l'ordre de
          grandeur, pas pour une liste de pesées dont personne ne sait la taille à l'avance.

        - 'tronque' est la raison d'être de cette méthode. Une liste coupée sans le dire est
          exactement le défaut de l'API — elle plafonne une page à cent lignes et n'en souffle
          mot — et un total calculé sur un morceau est un chiffre faux qui ne se signale pas.
          L'écran qui s'en sert doit l'afficher ; il reçoit ici de quoi le faire.

        @return array{items: list<array<string, mixed>>, total: int, tronque: bool}
    */
    public function allUpTo(string $endpoint, int $max, array $query = []): array
    {
        $items = [];
        $total = 0;
        $query['itemsPerPage'] = self::PAGE_MAX;

        for($numero = 1; ; $numero++) {
            $page = $this->page($endpoint, ['page' => $numero] + $query);
            $total = $page['total'];
            $items = [...$items, ...$page['items']];

            if(count($page['items']) < self::PAGE_MAX || count($items) >= $total || count($items) >= $max) {
                break;
            }
        }

        $retenus = array_slice($items, 0, $max);

        return [
            'items' => $retenus,
            'total' => $total,
            'tronque' => count($retenus) < $total,
        ];
    }

    public function item(string $endpoint, array $query = [], array $headers = []): ?array
    {
        $response = $this->api->request('GET', $endpoint, [
            'query' => $query,
            'headers' => $headers
        ]);
        if($response->getStatusCode() === 200) {
            return $response->toArray(false);
        }
        $this->throwFromResponse($response, $response->getStatusCode());
    }

    public function post(string $endpoint, array $data = [], array $headers = []): array
    {
        $response = $this->api->request('POST', $endpoint, [
            'json' => $data,
            'headers' => array_merge(['Content-Type' => 'application/json'], $headers)
        ]);

        $statusCode = $response->getStatusCode();

        if($statusCode >= 200 && $statusCode < 300) {
            return $this->corps($response); /*
                - '202 Accepted' et '204 No Content' n'ont pas de corps : les opérations en
                  'output: false' (mot de passe oublié, réinitialisation) répondent ainsi
            */
        }

        $this->throwFromResponse($response, $statusCode);
    }

    public function patch(string $endpoint, array $data = [], array $headers = []): array
    {
        $response = $this->api->request('PATCH', $endpoint, [
            'json' => $data,
            'headers' => array_merge(['Content-Type' => 'application/merge-patch+json'], $headers)
        ]);
        $statusCode = $response->getStatusCode();

        if($statusCode === 204) {
            return []; /*
                - 'No Content' succès sans corps
            */
        }

        if($statusCode === 200) {
            return $response->toArray(false);
        }

        $this->throwFromResponse($response, $statusCode);
    }

    public function delete(string $endpoint, array $headers = []): void
    {
        $response = $this->api->request('DELETE', $endpoint, [
            'headers' => $headers
        ]);
        $status = $response->getStatusCode();

        if(in_array($status, [200, 202, 204], true)) {
            return;
        }
        $this->throwFromResponse($response, $status);
    }

    /**
     * Permet de retourner le contenu brut de la réponse, utile pour les pdf ou fichier binaire renvoyer par le serveur
     */
    public function raw(string $endpoint, array $query = [], array $headers = []): array
    {
        $response = $this->api->request('GET', $endpoint, [
            'query' => $query,
            'headers' => array_merge(['Content-Type' => 'application/octet-stream'], $headers)
        ]);
        $status = $response->getStatusCode();

        if(!in_array($status, [200, 201], true)) {
            $this->throwFromResponse($response, $status);
        }

        return [
            'body' => $response->getContent(false),
            'content_type' => $response->getHeaders(false)['content-type'][0] ?? 'application/octet-stream',
            /*
                - LE NOM DU FICHIER VIENT DE L'API, et c'est pour ça qu'on relaie cet en-tête : elle
                  seule connaît le nom d'origine, le disque ne porte qu'un nom aléatoire. Le
                  fabriquer ici obligerait à redemander la pièce en JSON pour un simple libellé.
            */
            'disposition' => $response->getHeaders(false)['content-disposition'][0] ?? null,
            'status' => $status
        ];
    }

    public function multipart(string $endpoint, array $fields = [], array $files = [], string $method = 'POST'): array
    {
        $formFields = [];

        /*
            - UN SCALAIRE PART TEL QUEL, et c'est la correction du 25/11/2026. Tout passait par
              'json_encode', qui transforme 'DEMANDE_SOLDE' en '"DEMANDE_SOLDE"' — guillemets
              compris. L'API recevait un type de ligne qu'elle ne connaissait pas et refusait, en
              nommant d'ailleurs exactement la valeur attendue.
            - Ce helper n'avait jamais servi : il attendait le premier téléversement pour montrer
              ce défaut. Un tableau, lui, n'a pas de représentation en multipart et garde son JSON.
        */
        foreach($fields as $name => $value) {
            $formFields[$name] = is_scalar($value) ? (string) $value : json_encode($value);
        }

        foreach($files as $name => $uploadedFile) {
            $formFields[$name] = new DataPart(
                body: file_get_contents($uploadedFile->getRealPath()), /*
                    - Pour avoir le contenu brut et non le chemin
                */
                filename: $uploadedFile->getClientOriginalName(),
                contentType: $uploadedFile->getMimeType() ?? 'application/octet-stream',
            );
        }

        $formData = new FormDataPart($formFields);

        $url = str_starts_with($endpoint, 'http') ? $endpoint : $this->params->get('api.endpoint') . $endpoint;
        $token = $this->api->getToken();

        $headers = $formData->getPreparedHeaders()->toArray();
        $headers[] = 'Accept: application/ld+json';
        if ($token) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $response = $this->httpClient->request($method, $url, [
            'headers' => $headers,
            'body' => $formData->bodyToString() // 'bodyToString()' et non 'bodyToIterable()'
        ]);

        $status = $response->getStatusCode();
        if(in_array($status, [200, 201], true)) {
            return $response->toArray(false);
        }

        $this->throwFromResponse($response, $status);
    }

    /**
     * Le corps décodé, ou un tableau vide si la réponse n'en a pas.
     */
    private function corps(ResponseInterface $response): array
    {
        $brut = $response->getContent(false);

        if(trim($brut) === '') {
            return [];
        }

        try {
            return $response->toArray(false);
        } catch(\Throwable) {
            return []; /*
                - Une passerelle ou un pare-feu peut répondre en HTML : mieux vaut un tableau vide
                  qu'une 500 dont le message ne parle que de JSON
            */
        }
    }

    private function throwFromResponse(ResponseInterface $response, int $status): never
    {
        $body = $this->corps($response);
        $message = $body['detail'] ?? $body['description'] ?? $body['title'] ?? "Erreur API ({$status})";

        $violations = [];
        foreach($body['violations'] ?? [] as $v) {
            $field = $v['propertyPath'] ?? 'global';
            $violations[$field][] = $v['message'] ?? 'Erreur inconnue';
        }

        throw new ApiException(
            message: $message,
            code: $status,
            context: [
                'violations' => $violations, /*
                    - Un tableau indexé par champ
                */
                'raw' => $body /*
                    - Le body brut pour debug
                */
            ]
        );
    }

    /* Collections paginées
     */

    /**
     * Une collection avec ses métadonnées de pagination, telles que les renvoie API Platform.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function page(string $endpoint, array $query = []): array
    {
        $data = $this->get($endpoint, $query);

        return [
            'items' => $data['member'] ?? $data['hydra:member'] ?? [],
            'total' => (int) ($data['totalItems'] ?? $data['hydra:totalItems'] ?? 0),
        ];
    }
}