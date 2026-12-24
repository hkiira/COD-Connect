<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Http;
use App\Models\City;
use App\Models\DefaultCarrier;
use App\Models\Order;
use App\Models\Pickup;
use App\Models\Shipment;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\Validator;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use App\Helpers\ScrapingHelper;

class ScrapController extends Controller
{
    public static $url = 'https://api.asapdelivery.ma';
    public static $scrap_url = 'https://app.asapdelivery.ma';

    public function rest(Request $request, $entity, $id = null, $type = null)
    {
        switch ($entity) {
            case 'cities':
                return $this->cities();
            case 'check_cities':
                return $this->checkCities($request);
            case 'import':
                return $this->import($request);
            case 'login':
                return $this->login();
            case 'update_cities':
                return $this->updateCities();
            case 'last_statuses':
                return $this->getLastStatuses($id);
            case 'export':
                return $this->export($id);
            case 'get_order':
                return $this->getOrder($id);
            case 'orders':
                return $this->orders($id);
            case 'pickup':
                return $this->pickup($id);
            case 'sync_invoices':
                return $this->syncInvoices();
            case 'sync_orders':
                return $this->syncOrders();
            case 'sync_statuses':
                return $this->syncStatuses();
            case 'sync_returns':
                return $this->syncReturns();
            case 'invoices':
                return $this->invoices();
            case 'invoice_orders':
                return $this->invoiceOrders($id);
            case 'returns':
                return $this->returns();
            case 'return_orders':
                return $this->returnOrders($id);
            case 'create_pickup':
                return $this->createPickup();
            case 'print_pickup':
                return $this->printPickup($id);
            case 'order_history':
                return $this->historyOrder($id);
            case 'create_order':
                return $this->createOrder($id);
            default:
                return "productsuppliers";
        }
    }
    public function pickup($id)
    {
        $sessionId = $this->login();
        $pickup = Pickup::where('id', $id)->first();
        if ($pickup->carrier_id == 22) {
            foreach ($pickup->orders()->whereNull('shipping_code')->get() as $key => $order) {
                $total = 0;
                $qty = 0;
                $order->activePvas->map(function ($activePva) use (&$total, &$qty) {
                    $total += $activePva->pivot->quantity * $activePva->pivot->price;
                    $qty++;
                });
                $total = $total - $order->discount;
                $data = [
                    'nonce' => '86396d6332ae8331c3cebecb40c538db',
                    'phase' => 'shipping',
                    'state' => '1',
                    'id' => '0',
                    'client' => '5986',
                    'worker' => '',
                    'fullname' => $order->customer->name,
                    'phone' => $order->customer->phones->first()->title,
                    'code' => '',
                    'code2' => $order->code,
                    'city' => $order->customer->addresses->first()->city->title,
                    'address' => $order->customer->addresses->first()->title,
                    'fromstock' => '0',
                    'product' => implode("\n", $order->activePvas->map(function ($activePva) {
                        $variations = $activePva->variationAttribute->childVariationAttributes->map(function ($childVa) {
                            return $childVa->attribute->title;
                        });
                        return $activePva->product->title . ' : ' . implode(", ", $variations->toArray());
                    })->toArray()),
                    'qty1' => $qty,
                    'price' => $total,
                    'note' => '',
                    'change' => '0',
                    'openpackage' => '1',
                    'express' => '0',
                    'action' => 'addramassage',
                ];
                $order->update(['meta' => 1]);
                $this->createOrder($data, $sessionId);
                $asapOrder = $this->getOrder($order->code, $sessionId);
                if ($asapOrder) {
                    $order->update(['meta' => $asapOrder[0]['id'], 'shipping_code' => $asapOrder[0]['asap_code']]);
                }
            }
            return [
                'success' => true,
                'message' => 'Synchronisation effectuée avec succès.'
            ];
        }

        return [
            'success' => false,
            'message' => 'carrier non supporté pour la synchronisation des ramassages. Seul ASAP est supporté pour le moment.'
        ];
    }
    public function export($id)
    {
        $pickup = Pickup::where('id', $id)->first();
        if ($pickup->carrier_id == 24) {
            $xlsx = new SpeedafController();
            return $xlsx->exportPickupOrders($id);
        } elseif ($pickup->carrier_id == 22) {
            $xlsx = new AsapDeliveryController();
            return $xlsx->exportPickupOrders($id);
        } elseif ((int) $pickup->carrier_id === \App\Services\AfraShippingClient::carrierId()) {
            $xlsx = new AfraDeliveryController();
            return $xlsx->exportPickupOrders($id);
        }

        return [
            'success' => false,
            'message' => 'carrier non supporté pour la synchronisation des ramassages.'
        ];
    }
    public function import(Request $request)
    {
        try {
            $file = $request->file('file');
            $import = new class implements \Maatwebsite\Excel\Concerns\ToCollection, \Maatwebsite\Excel\Concerns\WithStartRow, \Maatwebsite\Excel\Concerns\WithCustomCsvSettings {
                public function collection(\Illuminate\Support\Collection $rows)
                {
                    // No specific processing is needed here for this implementation
                }

                public function startRow(): int
                {
                    return 2; // Start from row 2, skipping the header row
                }
                public function getCsvSettings(): array
                {
                    return [
                        'input_encoding' => 'UTF-8'
                    ];
                }
            };

            $importedData = Excel::toCollection($import, $file)->first();
            \App\Services\Notifications\OrderNotificationContext::asExternal(function () use ($importedData) {
                foreach ($importedData as $item) {
                    $order = Order::where("code", $item[3])->whereNull('shipment_id')->first();
                    if (!$order)
                        continue;
                    $id = 64;
                    switch ($item[1]) {
                        case 'Livré':
                            $id = 25;
                            break;
                        case 'Annuler':
                            $id = 33;
                            break;
                        default:
                            $id = 64;
                            break;
                    }

                    $orderData = [
                        [
                            "id" => $order->id,
                            'shipping_code' => $item[2],
                            "comment" => [
                                "id" => $id,
                                "title" => $item[1]
                            ]
                        ]
                    ];
                    OrderController::update(new Request($orderData));
                }
            }, 'carrier');
            return response()->json([
                'success' => true,
                'message' => 'File imported successfully',
                'count' => $importedData->count()
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Import failed: ' . $e->getMessage()
            ], 400);
        }
    }
    public function returnOrders($returnId)
    {
        $sessionId = $this->login();
        $client = new Client([
            'base_uri' => self::$scrap_url,
            'cookies' => true,
        ]);

        $response = $client->get('/exportbls.php?id=' . $returnId, [
            'headers' => [
                'Cookie' => $sessionId,
            ]
        ]);

        $htmlContent = $response->getBody()->getContents();
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        @$dom->loadHTML($htmlContent);
        libxml_clear_errors();
        $xpath = new \DOMXPath($dom);
        $rows = $xpath->query('//table/tr[not(contains(@class, "lx-first-tr"))]');
        $data = [];

        foreach ($rows as $row) {
            $cells = $row->getElementsByTagName('td');
            if ($cells->length >= 4) {
                $data[] = [
                    'num' => trim($cells->item(0)->textContent),
                    'code' => trim($cells->item(1)->textContent),
                    'phone' => trim($cells->item(2)->textContent),
                    'city' => trim($cells->item(3)->textContent),
                    'price' => trim($cells->item(4)->textContent),
                ];
            }
        }
        return $data;
    }
    public function getOrder($code, $sessionId = null)
    {
        $sessionId = $sessionId ?? $this->login();
        $client = new Client([
            'base_uri' => self::$scrap_url,
            'cookies' => true,
        ]);

        $response = $client->post('/inc/ramassage.php', [
            'form_params' => [
                "state" => "1",
                "keyword" => $code,
                "client" => "",
                "worker" => "",
                "city" => "",
                "ids" => "",
                "st" => "",
                "change" => "",
                "stock" => "",
                "datestart" => "",
                "dateend" => "",
                "datestartupdate" => "",
                "dateendupdate" => "",
                "start" => "0",
                "nbpage" => "10",
                "sortby" => "dateadd",
                "orderby" => "ASC",
                "action" => "loadramassages"
            ],
            'headers' => [
                'Cookie' => $sessionId,
            ]
        ]);

        $htmlContent = $response->getBody()->getContents();
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        @$dom->loadHTML($htmlContent);
        libxml_clear_errors();
        $xpath = new \DOMXPath($dom);
        $rows = $xpath->query('//table/tr[not(contains(@class, "lx-first-tr"))]');
        $data = [];

        foreach ($rows as $row) {
            $cells = $row->getElementsByTagName('td');
            if ($cells->length >= 12) {
                $input = $cells->item(0)->getElementsByTagName('input')->item(0);
                $id = $input ? $input->getAttribute('value') : null;
                $date = trim($cells->item(2)->textContent);
                $destinataire = utf8_decode(trim($cells->item(3)->textContent));
                $phone = trim($cells->item(4)->textContent);
                $city = trim($cells->item(5)->textContent);
                $price = trim($cells->item(6)->textContent);
                $state = utf8_decode(trim($cells->item(7)->textContent));
                $ischange = trim($cells->item(8)->textContent);
                $asapCode = trim($cells->item(9)->textContent);
                $code = trim($cells->item(10)->textContent);
                $product = utf8_decode(trim($cells->item(11)->textContent));
                $data[] = [
                    'id' => $id,
                    'date' => $date,
                    'destinataire' => $destinataire,
                    'phone' => $phone,
                    'city' => $city,
                    'price' => $price,
                    'state' => $state,
                    'ischange' => $ischange,
                    'asap_code' => $asapCode,
                    'code' => $code,
                    'product' => $product,
                ];
            }
        }
        return $data;
    }
    public function createOrder($dataOrder, $sessionId)
    {
        $sessionId = $sessionId ?? $this->login();
        $client = new Client([
            'base_uri' => self::$scrap_url,
            'cookies' => true,
            'verify' => false,
        ]);

        $response = $client->post('/inc/ramassage.php', [
            'form_params' => $dataOrder,
            'headers' => [
                'Cookie' => $sessionId,
            ]
        ]);

        $uploadResponse = $response->getBody()->getContents();

        if (trim($uploadResponse) === '') {
            return [
                'success' => true,
                'message' => 'Commande synchronisé avec succès.'
            ];
        } else {
            return [
                'success' => false,
                'message' => $uploadResponse
            ];
        }
    }
    public function historyOrder($orderId)
    {
        $sessionId = $this->login();
        $client = new Client([
            'base_uri' => self::$scrap_url,
            'cookies' => true,
            'verify' => false,
        ]);

        $response = $client->post('/inc/colis.php', [
            'form_params' => [
                'id' => $orderId,
                'action' => 'showcolihistory',
            ],
            'headers' => [
                'Cookie' => $sessionId,
            ]
        ]);

        return $response->getBody()->getContents();
    }
    public function createPickup()
    {
        $sessionId = $this->login();
        if (!$sessionId) {
            return 'Erreur : Impossible de récupérer PHPSESSID';
        }

        $client = new Client([
            'base_uri' => 'https://app.asapdelivery.ma',
            'verify' => false,
        ]);

        $response = $client->post('/inc/ramassage.php', [
            'headers' => [
                'Cookie' => $sessionId,
                'Referer' => 'https://app.asapdelivery.ma/ramassage.php',
                'Origin' => 'https://app.asapdelivery.ma',
                'X-Requested-With' => 'XMLHttpRequest',
            ],
            'form_params' => [
                'nonce' => '86396d6332ae8331c3cebecb40c538db',
                "ids" => [127343], // Placeholder IDs
                'client' => '5986',
                'action' => 'createbr1',
            ],
        ]);
        return $response->getBody()->getContents();
    }
    public function printPickup($id)
    {
        $sessionId = $this->login();
        $client = new Client([
            'base_uri' => self::$scrap_url,
            'cookies' => true,
            'verify' => false,
        ]);

        $response = $client->get('/printtickets.php?id=' . $id . '&model=3', [
            'headers' => [
                'Cookie' => $sessionId,
            ]
        ]);

        return $response->getBody()->getContents();
    }

    public function returns()
    {
        $sessionId = $this->login();
        $client = new Client([
            'base_uri' => self::$scrap_url,
            'cookies' => true,
            'verify' => false,
        ]);

        $response = $client->post('/inc/bls.php', [
            'form_params' => [
                "state" => "1",
                "type" => "BRC",
                "action" => "loadbls"
            ],
            'headers' => [
                'Cookie' => $sessionId,
            ]
        ]);

        $htmlContent = $response->getBody()->getContents();
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        @$dom->loadHTML($htmlContent);
        libxml_clear_errors();
        $xpath = new \DOMXPath($dom);
        $rows = $xpath->query('//table/tr[not(contains(@class, "lx-first-tr"))]');
        $data = [];

        foreach ($rows as $row) {
            $cells = $row->getElementsByTagName('td');
            if ($cells->length >= 7) {
                $input = $cells->item(0)->getElementsByTagName('input')->item(0);
                $id = $input ? $input->getAttribute('value') : null;
                $code = trim($cells->item(2)->textContent);
                $exportLink = "exportbls.php?id=" . $id . "&type=BRC&code=" . $code;

                $data[] = [
                    'id' => $id,
                    'employee' => trim($cells->item(1)->textContent),
                    'code' => $code,
                    'nb_colis' => trim($cells->item(3)->textContent),
                    'note' => trim($cells->item(4)->textContent),
                    'status' => trim($cells->item(5)->textContent),
                    'date_creation' => trim($cells->item(6)->textContent),
                    'export_link' => $exportLink,
                ];
            }
        }
        return $data;
    }

    public function instanceOrders($statusId)
    {
        $sessionId = $this->login();
        $client = new Client([
            'base_uri' => self::$scrap_url,
            'cookies' => true,
            'verify' => false,
        ]);

        $response = $client->post('/inc/ramassage.php', [
            'form_params' => [
                "state" => "1",
                "status" => "" . $statusId,
                "action" => "loadramassages"
            ],
            'headers' => [
                'Cookie' => $sessionId,
            ]
        ]);

        $htmlContent = $response->getBody()->getContents();
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        @$dom->loadHTML($htmlContent);
        libxml_clear_errors();
        $xpath = new \DOMXPath($dom);
        $rows = $xpath->query('//table/tr[not(contains(@class, "lx-first-tr"))]');
        $data = [];

        foreach ($rows as $row) {
            $cells = $row->getElementsByTagName('td');
            if ($cells->length >= 12) {
                $input = $cells->item(0)->getElementsByTagName('input')->item(0);
                $id = $input ? $input->getAttribute('value') : null;

                $data[] = [
                    'id' => $id,
                    'asap_code' => trim($cells->item(9)->textContent),
                    'space_code' => trim($cells->item(10)->textContent),
                ];
            }
        }
        return $data;
    }
    public function getLastStatuses($keyword)
    {
        $sessionId = $this->login();
        $client = new Client([
            'base_uri' => self::$scrap_url,
            'cookies' => true,
            'verify' => false,
        ]);

        $response = $client->post('/inc/colis.php', [
            'form_params' => [
                "state" => "1",
                "keyword" => $keyword,
                "client" => "",
                "worker" => "",
                "city" => "",
                "ids" => "",
                "st" => "",
                "change" => "",
                "stock" => "",
                "datestart" => "",
                "dateend" => "",
                "datestartupdate" => "",
                "dateendupdate" => "",
                "start" => "0",
                "nbpage" => "10",
                "sortby" => "dateadd",
                "orderby" => "ASC",
                "action" => "loadcolis"
            ],
            'headers' => [
                'Cookie' => $sessionId,
            ]
        ]);

        $htmlContent = $response->getBody()->getContents();

        if (empty($htmlContent)) {
            return [];
        }

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        @$dom->loadHTML($htmlContent);
        libxml_clear_errors();
        $xpath = new \DOMXPath($dom);
        $rows = $xpath->query('//table/tr[not(contains(@class, "lx-first-tr"))]');
        $data = [];
        foreach ($rows as $row) {
            $cells = $row->getElementsByTagName('td');
            if ($cells->length >= 12) {
                $input = $cells->item(0)->getElementsByTagName('input')->item(0);
                $id = $input ? $input->getAttribute('value') : null;
                // Get invoice ID from the checkbox input's value.
                $created = trim($cells->item(2)->textContent);
                $receiver = utf8_decode(trim($cells->item(3)->textContent));
                $phone = trim($cells->item(4)->textContent);
                $address = trim($cells->item(5)->textContent);
                $city = trim($cells->item(6)->textContent);
                $price = trim($cells->item(7)->textContent);
                // Get action links from the last cell.
                $state = trim($cells->item(8)->textContent);
                $note = trim($cells->item(9)->textContent);
                $change = trim($cells->item(11)->textContent);
                $asapCode = trim($cells->item(12)->textContent);
                $spaceCode = trim($cells->item(13)->textContent);
                $product = trim($cells->item(14)->textContent);
                $stock = trim($cells->item(15)->textContent);
                $data[] = [
                    'id' => $id,
                    'created' => $created,
                    'receiver' => $receiver,
                    'phone' => $phone,
                    'address' => $address,
                    'city' => $city,
                    'price' => $price,
                    'state' => $state,
                    'change' => $change,
                    'asap_code' => $asapCode,
                    'space_code' => $spaceCode,
                    'product' => $product,
                    'stock' => $stock,
                ];
            }
        }
        return $data;
    }

    public function login()
    {
        $curl = curl_init();
        $headers[] = 'Content-Type: application/json';
        $body = [
            'username' => 'styemen.ma@gmail.com',
            'password' => 'azerty',
        ];
        $body = http_build_query($body);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_HEADER, false);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
        $data = [
            "url" => "https://app.asapdelivery.ma/login.php",
            "disableRedirection" => "true"
        ];
        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($curl, CURLOPT_HTTPHEADER, array(
            "Accept: */*",
        ));
        curl_setopt($curl, CURLOPT_HEADER, true); // Get headers
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLINFO_HEADER_OUT, true);
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, false);      // Include headers in output
        $response = \App\Services\ScrapeDoService::executeCurl($curl, $data);
        curl_close($curl);

        // Use the header size to split headers from body
        $headerSize = strpos($response, "\r\n\r\n");
        $headerText = ($headerSize !== false) ? substr($response, 0, $headerSize) : $response;

        // Parse Set-Cookie for PHPSESSID
        preg_match('/PHPSESSID=([^;]+)/i', $headerText, $matches);
        if (isset($matches[1])) {
            return "PHPSESSID=" . trim($matches[1]);
        }

        return null;
    }
    public function orders($id)
    {

    }

    public function invoices()
    {
        $sessionId = $this->login();
        $client = new Client([
            'base_uri' => self::$scrap_url,
            'cookies' => true,
            'verify' => false,
        ]);

        $response = $client->post('/inc/factures.php', [
            'form_params' => [
                "state" => "1",
                "type" => "FC",
                "action" => "loadfactures",
                "start" => "0",
                "nbpage" => "1000",
            ],
            'headers' => [
                'Cookie' => $sessionId,
            ]
        ]);

        $htmlContent = $response->getBody()->getContents();
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        @$dom->loadHTML($htmlContent);
        libxml_clear_errors();
        $xpath = new \DOMXPath($dom);
        $rows = $xpath->query('//table/tr[not(contains(@class, "lx-first-tr"))]');
        $data = [];

        foreach ($rows as $row) {
            $cells = $row->getElementsByTagName('td');
            if ($cells->length >= 11) {
                $input = $cells->item(0)->getElementsByTagName('input')->item(0);
                $id = $input ? $input->getAttribute('value') : null;
                // Extract the text content from each cell.
                $employee = trim($cells->item(1)->textContent);
                $code = trim($cells->item(2)->textContent);
                $nb_colis = trim($cells->item(3)->textContent);
                $montant = trim($cells->item(4)->textContent);
                $mas_ch = trim($cells->item(5)->textContent);
                $note = trim($cells->item(6)->textContent);
                $dateCreation = trim($cells->item(7)->textContent);
                $dateVersement = trim($cells->item(8)->textContent);
                $status = trim($cells->item(9)->textContent);
                // Get action links from the last cell.
                $actionCell = $cells->item(10);
                $links = $actionCell->getElementsByTagName('a');
                $printLink = $links->length > 0 ? $links->item(0)->getAttribute('href') : null;
                $exportLink = $links->length > 1 ? $links->item(1)->getAttribute('href') : null;
                $data[] = [
                    'id' => $id,
                    'employee' => $employee,
                    'code' => $code,
                    'nb_colis' => $nb_colis,
                    'montant' => $montant,
                    'mas_ch' => $mas_ch,
                    'note' => $note,
                    'date_creation' => $dateCreation,
                    'date_versement' => $dateVersement,
                    'status' => $status,
                    'print_link' => $printLink,
                    'export_link' => $exportLink,
                ];
            }
        }
        return $data;
    }
    public function syncStatuses()
    {

    }
    public function syncOrders()
    {
        $updatedCount = 0;
        $chunkSize = 50; // Process 50 orders at a time to prevent timeouts

        $ordersQuery = Order::where('account_id', getAccountUser()->account_id)
            ->with("activePhones")
            ->whereIn('pickup_id', Pickup::where('carrier_id', 22)->pluck('id')->toArray())
            ->whereNull('shipment_id')
            ->whereIn('order_status_id', [4])
            ->orderBy('created_at', 'desc');

        $totalOrders = $ordersQuery->count();

        \App\Services\Notifications\OrderNotificationContext::asExternal(function () use ($ordersQuery, $chunkSize, &$updatedCount) {
        $ordersQuery->chunkById($chunkSize, function ($orders) use (&$updatedCount) {
            $orderData = [];
            foreach ($orders as $order) {
                $asapHistory = null;

                if ($order->shipping_code && $order->shipping_code !== 'non') {
                    $asapHistory = collect($this->getOrder($order->shipping_code))->first();
                }

                if (!$asapHistory) {
                    $asapHistory = collect($this->getOrder($order->code))->first();
                }

                if ($asapHistory) {
                    $id = 0;
                    switch ($asapHistory['state']) {
                        case 'En attente de ramassage':
                            break;
                        case 'Ramassé':
                            $id = 65;
                            break;
                        case 'Receptionné':
                        case 'Receptionné Programé: Lundi, Mardi, Mercredi, Jeudi, Vendredi, Samedi, Dimanche':
                            $id = 64;
                            break;
                        case 'Expédié':
                            $id = 29;
                            break;
                        case 'Reçu par livreur':
                        case 'Changement client':
                        case 'Interessé':
                        case 'Demande de suivi':
                        case 'Change':
                        case 'Programmé':
                        case 'Changement numéro':
                        case 'En attente d\'appel du client':
                        case 'Numéro Incorrect':
                            $id = 64;
                            break;
                        case 'Faux destination':
                        case 'Hors zone':
                        case 'Hors zone 1':
                            $id = 62;
                            break;
                        case 'Injoignable':
                        case 'Injoignable Programé: Lundi, Mardi, Mercredi, Jeudi, Vendredi, Samedi':
                        case 'pas de réponse 2 fois':
                        case 'pas de réponse 3 fois':
                        case 'pas de réponse 4 fois':
                        case 'Pas de réponse LV':
                        case 'Pas de réponse 5 fois':
                        case 'Pas de réponse ( suivi )':
                        case 'Injoignable ( suivi )':
                        case 'Injoignable 1':
                            $id = 31;
                            break;
                        case 'Pas de réponse':
                        case 'Pas de réponse 1':
                            $id = 42;
                            break;
                        case 'Annulé':
                        case 'Annulé 1':
                        case 'Demande de retour':
                        case 'Retour vers agence casa':
                        case 'Retour reçu agence casa':
                        case 'Retour client expédié':
                        case 'Retour client reçu':
                        case 'En attente de retour':
                        case 'A retourner vers agence principal casa':
                        case 'Annuler ( suivi ) 1':
                        case 'Annuler ( suivi )':
                            $id = 33;
                            break;
                        case 'Refusé':
                        case 'Refusé 1':
                            $id = 34;
                            break;
                        case 'Reporté':
                        case 'Reporté ( suivi )':
                            $id = 28;
                            break;
                        case 'Livré':
                        case 'Livré (Changé)':
                        case 'Livré (Payé)':
                            $id = 25;
                            break;
                        case 'en voyage':
                            $id = 35;
                            break;
                        case 'Double Commande':
                            $id = 58;
                            break;
                        default:
                            $id = 28;
                            break;
                    }

                    if (str_contains($asapHistory['state'], "Reporté"))
                        $id = 28;
                    if (str_contains($asapHistory['state'], "Programmé"))
                        $id = 64;
                    if (str_contains($asapHistory['state'], "pas de réponse"))
                        $id = 31;
                    if (str_contains($asapHistory['state'], "Mise en distribution"))
                        $id = 64;

                    if ($id == 0) {
                        continue;
                    }

                    $orderData[] = [
                        "id" => $order->id,
                        'meta' => $asapHistory['id'] ?: $order->meta,
                        'shipping_code' => $asapHistory['asap_code'],
                        "comment" => [
                            "id" => $id,
                            "title" => $asapHistory['state']
                        ]
                    ];
                    $updatedCount++;
                } else {
                    $orderData[] = [
                        "id" => $order->id,
                        'shipping_code' => null,
                        'shipment_id' => null,
                        'comment' => [
                            "id" => 29,
                            "title" => "en cours de traitement"
                        ]
                    ];
                }
            }
            if (!empty($orderData)) {
                OrderController::update(new Request($orderData), $local = 2);
            }
        });
        }, 'asap');

        return [
            'success' => true,
            'message' => "Synchronisation effectuée avec succès. $updatedCount / $totalOrders commandes mises à jour.",
        ];
    }
    public function invoiceOrders($invoiceId)
    {
        $sessionId = $this->login();
        $client = new Client([
            'base_uri' => self::$scrap_url,
            'cookies' => true,
            'verify' => false,
        ]);

        $response = $client->get('/exportfactures.php?id=' . $invoiceId, [
            'headers' => [
                'Cookie' => $sessionId,
            ]
        ]);

        $htmlContent = $response->getBody()->getContents();
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        @$dom->loadHTML($htmlContent);
        libxml_clear_errors();
        $xpath = new \DOMXPath($dom);
        $rows = $xpath->query('//table/tr[not(contains(@class, "lx-first-tr"))]');
        $data = [];

        foreach ($rows as $row) {
            $cells = $row->getElementsByTagName('td');
            if ($cells->length >= 7) {
                $data[] = [
                    'num' => trim($cells->item(0)->textContent),
                    'code' => trim($cells->item(1)->textContent),
                    'phone' => trim($cells->item(2)->textContent),
                    'city' => trim($cells->item(3)->textContent),
                    'price' => trim($cells->item(4)->textContent),
                ];
            }
        }
        return $data;
    }
    public function syncInvoices()
    {
        $datas = $this->invoices();
        foreach ($datas as $key => $data) {
            $hasInvoice = Shipment::where('title', $data['code'])->first();
            if (!$hasInvoice) {
                $getAsapOrders = $this->invoiceOrders($data['id']);
                $orders = [];
                foreach ($getAsapOrders as $key => $asapOrder) {
                    $order = null;
                    if ($asapOrder['code'])
                        $order = Order::where('shipping_code', $asapOrder['code'])->first();
                    if ($order)
                        $orders[] = ['id' => $order->id];
                }
                $requestData = new Request([['carrier_id' => 22, 'shipment_type_id' => 1, 'warehouse_id' => 30, 'statut' => 1, 'title' => $data['code'], 'orders' => $orders]]);
                ShipmentController::store($requestData);
            }
        }

        return [
            "statut" => 1,
            "data" => "Factures synchronisées avec succès."
        ];
    }
    public function syncReturns()
    {
        $datas = $this->returns();
        foreach ($datas as $key => $data) {
            $hasInvoice = Shipment::where('title', $data['code'])->first();
            if (!$hasInvoice) {
                $getAsapOrders = $this->returnOrders($data['id']);
                $orders = [];
                foreach ($getAsapOrders as $key => $asapOrder) {
                    $order = null;
                    if ($asapOrder['code'])
                        $order = Order::where('shipping_code', $asapOrder['code'])->first();
                    if ($order)
                        $orders[] = ['id' => $order->id, 'carrier_price' => 0];
                }
                $requestData = new Request([['carrier_id' => 22, 'shipment_type_id' => 2, 'warehouse_id' => 30, 'statut' => 1, 'title' => $data['code'], 'orders' => $orders]]);
                ShipmentController::store($requestData);
            }
        }

        return [
            "statut" => 1,
            "data" => "Retours synchronisés avec succès."
        ];
    }
    public function cities()
    {
        $response = Http::get(self::$url . "/cities.php");
        $cities = $response->json();
        return [
            "statut" => 1,
            "data" => $cities
        ];
    }

    public function updateCities()
    {
        $response = Http::get(self::$url . "/cities.php");
        $decoded = $response->json();
        if ($decoded) {
            $cities = collect($decoded)->map(function ($defaultCity) {
                $city = DefaultCarrier::where('city_id_carrier', $defaultCity['ID'])->where('carrier_id', 22)->first();
                if ($city) {
                    $city->update([
                        'statut' => 1,
                        'name' => $defaultCity['City'],
                    ]);
                    return $city->city_id;
                } else {
                    $city = DefaultCarrier::where('name', $defaultCity['City'])->where('carrier_id', 22)->first();
                    if ($city) {
                        $city->update([
                            'statut' => 1,
                            'city_id_carrier' => $defaultCity['ID'],
                        ]);
                        return $city->city_id;
                    } else {
                        $city = City::where('title', 'like', "%{$defaultCity['City']}%")->first();
                        if ($city) {
                            $defaultCity = DefaultCarrier::create([
                                'carrier_id' => 22,
                                'city_id' => $city->id,
                                'name' => $defaultCity['City'],
                                'city_id_carrier' => $defaultCity['ID'],
                                'price' => $defaultCity['Delivered_Fees'],
                                'return' => $defaultCity['Returned_Fees'],
                                'delivery_time' => 1,
                            ]);
                            return $defaultCity->city_id;
                        } else {
                            $newCity = City::create([
                                'title' => $defaultCity['City'],
                            ]);
                            DefaultCarrier::create([
                                'carrier_id' => 22,
                                'city_id' => $newCity->id,
                                'name' => $defaultCity['City'],
                                'city_id_carrier' => $defaultCity['ID'],
                                'price' => $defaultCity['Delivered_Fees'],
                                'return' => $defaultCity['Returned_Fees'],
                                'delivery_time' => 1,
                            ]);
                            return $defaultCity->city_id;
                        }
                    }
                }
            })->filter()->values()->toArray();
            return [
                "statut" => 1,
                "data" => [$cities]
            ];
        } else {
            return [
                "statut" => 0,
                "data" => "probléme de connexion"
            ];
        }
    }
    public function checkCities(Request $request)
    {
        $validator = Validator::make($request->except('_method'), [
            'orders.*' => [
                'required',
                function ($attribute, $value, $fail) {
                    $order = Order::where('id', $value)->whereIn('order_status_id', [1, 2, 3, 4])->first();
                    if (!$order) {
                        $fail("Déja envoyée");
                    }
                },
            ],
        ]);
        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'data' => $validator->errors(),
            ]);
        }
        ;

        $cityUpdated = $this->updateCities();
        if (1 == $cityUpdated['statut']) {
            $orders = collect($request['orders'])->map(function ($orderId) {
                $order = Order::find($orderId);
                $cityExist = $order->city->defaultCarriers()->where(['carrier_id' => 22, 'statut' => 1])->first();
                if (!$cityExist)
                    return $order->id;
            })->filter()->values()->toArray();
            return [
                "statut" => 1,
                "data" => $orders
            ];
        }
        return [
            "statut" => 0,
            "data" => "probléme data"
        ];
    }
}