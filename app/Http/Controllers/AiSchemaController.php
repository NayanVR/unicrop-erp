<?php

namespace App\Http\Controllers;

use App\Models\AiToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The OpenAPI description Open WebUI reads to learn what tools it has.
 *
 * It is built from the key doing the asking, so a model is only told about
 * what that key may actually do — it cannot try to place an order with a
 * read-only key and then explain the refusal to the person.
 */
class AiSchemaController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var AiToken $token */
        $token = $request->attributes->get('ai_token');

        $paths = [];

        if ($token->allows('read')) {
            $paths['/api/ai/products'] = $this->get(
                'searchProducts',
                'Find a product and its selling rate, GST and stock. Use this before placing an order, to get the exact product name and rate.',
                'Part of the product name. Leave empty to list what there is.',
            );

            $paths['/api/ai/parties'] = $this->get(
                'searchParties',
                'Find a customer or supplier and their id, phone, city and GST number.',
                'Part of the party name.',
                [[
                    'name' => 'type', 'in' => 'query', 'required' => false,
                    'schema' => ['type' => 'string', 'enum' => ['customer', 'supplier']],
                    'description' => 'Narrow it to customers or to suppliers.',
                ]],
            );

            $paths['/api/ai/stock'] = $this->get(
                'checkStock',
                'How much of a material is in stock, and whether it has run low.',
                'Part of the material name.',
            );

            $paths['/api/ai/orders/{number}'] = [
                'get' => [
                    'operationId' => 'getOrder',
                    'summary'     => 'Look up one order by its number, with its items and status.',
                    'parameters'  => [[
                        'name' => 'number', 'in' => 'path', 'required' => true,
                        'schema' => ['type' => 'string'],
                        'description' => 'The order number, such as ORD-0042.',
                    ]],
                    'responses'   => $this->responses(),
                ],
            ];
        }

        if ($token->allows('orders.create')) {
            $paths['/api/ai/orders'] = [
                'post' => [
                    'operationId' => 'createOrder',
                    'summary'     => 'Start an order. It is saved as a draft for someone to check and confirm, never placed outright.',
                    'requestBody' => $this->body([
                        'customer'    => ['type' => 'string', 'description' => "The customer's name."],
                        'party_id'    => ['type' => 'integer', 'description' => 'The party id from searchParties, when the customer is already on file.'],
                        'phone'       => ['type' => 'string'],
                        'destination' => ['type' => 'string', 'description' => 'Where it is going.'],
                        'notes'       => ['type' => 'string'],
                        'items'       => [
                            'type'  => 'array',
                            'description' => 'What is being ordered. Get the product names and rates from searchProducts first.',
                            'items' => [
                                'type' => 'object',
                                'required' => ['product', 'quantity'],
                                'properties' => [
                                    'product'     => ['type' => 'string', 'description' => 'The product name, exactly as searchProducts gives it.'],
                                    'packing'     => ['type' => 'string', 'description' => 'Pack size, such as "1 Ltr".'],
                                    'quantity'    => ['type' => 'number'],
                                    'rate'        => ['type' => 'number', 'description' => "Leave it out to use the product's own selling rate."],
                                    'gst_percent' => ['type' => 'number'],
                                ],
                            ],
                        ],
                    ], ['customer', 'items']),
                    'responses'   => $this->responses(),
                ],
            ];
        }

        if ($token->allows('bills.create')) {
            $paths['/api/ai/purchase-bills'] = [
                'post' => [
                    'operationId' => 'recordPurchaseBill',
                    'summary'     => 'Record a purchase bill received from a supplier.',
                    'requestBody' => $this->body([
                        'vendor'         => ['type' => 'string', 'description' => 'Who the bill is from.'],
                        'bill_number'    => ['type' => 'string'],
                        'bill_date'      => ['type' => 'string', 'format' => 'date', 'description' => 'YYYY-MM-DD.'],
                        'amount'         => ['type' => 'number', 'description' => 'The amount before GST.'],
                        'gst_amount'     => ['type' => 'number'],
                        'payment_status' => ['type' => 'string', 'enum' => ['unpaid', 'partial', 'paid']],
                        'category'       => ['type' => 'string'],
                        'notes'          => ['type' => 'string'],
                    ], ['vendor', 'bill_date', 'amount']),
                    'responses'   => $this->responses(),
                ],
            ];
        }

        return response()->json([
            'openapi' => '3.1.0',
            'info'    => [
                'title'       => 'Unicrop ERP tools',
                'version'     => '1.0.0',
                'description' => "Tools for working in the Unicrop Biochem ERP. Everything happens as the user this key belongs to, so the same permissions apply. Orders are saved as drafts for a person to confirm.\n\nLook a product or party up before writing anything down, so the names and rates are the real ones.",
            ],
            'servers' => [['url' => rtrim(config('app.url'), '/')]],
            'paths'   => $paths,
        ], 200, [], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /**
     * @param  array<int, array<string, mixed>>  $extra
     * @return array<string, mixed>
     */
    private function get(string $id, string $summary, string $queryDescription, array $extra = []): array
    {
        return [
            'get' => [
                'operationId' => $id,
                'summary'     => $summary,
                'parameters'  => array_merge([[
                    'name' => 'q', 'in' => 'query', 'required' => false,
                    'schema' => ['type' => 'string'],
                    'description' => $queryDescription,
                ]], $extra),
                'responses'   => $this->responses(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  array<int, string>  $required
     * @return array<string, mixed>
     */
    private function body(array $properties, array $required): array
    {
        return [
            'required' => true,
            'content'  => ['application/json' => ['schema' => [
                'type'       => 'object',
                'required'   => $required,
                'properties' => $properties,
            ]]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function responses(): array
    {
        return [
            '200' => [
                'description' => 'Done. `message` is a sentence to pass back to the person; `data` holds the detail.',
                'content'     => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => [
                        'message' => ['type' => 'string'],
                        'data'    => ['description' => 'The result.'],
                    ],
                ]]],
            ],
            '403' => ['description' => 'This key is not allowed to do that.'],
            '422' => ['description' => 'Something was missing or wrong; `errors` says what.'],
        ];
    }
}
