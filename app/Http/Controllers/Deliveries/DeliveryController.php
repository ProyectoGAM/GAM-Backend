<?php

namespace App\Http\Controllers\Deliveries;

use App\Actions\CustomersAndAccounts\RecordCustomerPaymentAction;
use App\Actions\Deliveries\AddDeliveryLoadAction;
use App\Actions\Deliveries\CloseDeliveryAction;
use App\Actions\Deliveries\CorrectDeliveryPaymentAction;
use App\Actions\Deliveries\CorrectDeliveryStopAction;
use App\Actions\Deliveries\PublishDeliveryLocationsAction;
use App\Actions\Deliveries\ReconcileDeliveryAction;
use App\Actions\Deliveries\RecordDeliveryStopAction;
use App\Actions\Deliveries\ReviewLateDeliveryOperationAction;
use App\Actions\Deliveries\StartDeliveryAction;
use App\Enums\Deliveries\DeliveryStatus;
use App\Enums\FarmStructure\ProductionUnitStatus;
use App\Http\Requests\Deliveries\CloseDeliveryRequest;
use App\Http\Requests\Deliveries\CorrectDeliveryPaymentRequest;
use App\Http\Requests\Deliveries\CorrectDeliveryStopRequest;
use App\Http\Requests\Deliveries\CurrentDeliveriesRequest;
use App\Http\Requests\Deliveries\ListDeliveriesRequest;
use App\Http\Requests\Deliveries\ListDeliveryClientsRequest;
use App\Http\Requests\Deliveries\ListDeliveryOperationReviewsRequest;
use App\Http\Requests\Deliveries\ListDeliveryProductionUnitsRequest;
use App\Http\Requests\Deliveries\ReconcileDeliveryRequest;
use App\Http\Requests\Deliveries\ReviewLateDeliveryOperationRequest;
use App\Http\Requests\Deliveries\ShowDeliveryRequest;
use App\Http\Requests\Deliveries\StartDeliveryRequest;
use App\Http\Requests\Deliveries\StoreDeliveryLoadRequest;
use App\Http\Requests\Deliveries\StoreDeliveryLocationsRequest;
use App\Http\Requests\Deliveries\StoreDeliveryPaymentRequest;
use App\Http\Requests\Deliveries\StoreDeliveryStopRequest;
use App\Http\Resources\CustomersAndAccounts\CustomerMovementResource;
use App\Http\Resources\CustomersAndAccounts\DeliveryClientResource;
use App\Http\Resources\Deliveries\DeliveryOperationReviewResource;
use App\Http\Resources\Deliveries\DeliveryResource;
use App\Http\Resources\Deliveries\DeliveryStopResource;
use App\Models\CustomersAndAccounts\Customer;
use App\Models\Deliveries\Delivery;
use App\Models\Deliveries\DeliveryOperationReview;
use App\Models\FarmStructure\ProductionUnit;
use App\Queries\CustomersAndAccounts\ListCustomersQuery;
use App\Queries\Deliveries\ListDeliveriesQuery;
use App\Queries\Deliveries\ShowDeliveryQuery;
use App\Services\Deliveries\DeliveryLoadUnits;
use App\Services\IdentityAndAccess\OperationPinVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

final readonly class DeliveryController
{
    public function clients(ListDeliveryClientsRequest $request, ListCustomersQuery $query): AnonymousResourceCollection
    {
        return DeliveryClientResource::collection($query->operational($request->validated()));
    }

    public function clientHistory(ListDeliveryClientsRequest $request, Customer $cliente, ListCustomersQuery $query): JsonResponse
    {
        return response()->json(['data' => $query->deliveryHistory($cliente)]);
    }

    public function payment(StoreDeliveryPaymentRequest $request, Delivery $reparto, RecordCustomerPaymentAction $action): AnonymousResourceCollection|JsonResponse
    {
        $data = $request->attributesForAction();
        $customer = Customer::query()->where('public_id', $data['client_reference'])->firstOrFail();
        unset($data['client_reference'], $data['idempotency_key']);
        $operation = $action->execute($customer, $request->actor(), $data, $request->idempotencyKey(), $reparto);
        if (isset($operation->result['delivery_review_id'])) {
            return $this->reviewReceipt($reparto->operationReviews()->with(['submission', 'decision'])->findOrFail($operation->result['delivery_review_id']));
        }

        return CustomerMovementResource::collection($operation->movements()->with(['account.customer', 'operation', 'delivery', 'original', 'reversal'])->get());
    }

    public function correctPayment(CorrectDeliveryPaymentRequest $request, Delivery $reparto, string $cobro, CorrectDeliveryPaymentAction $action): AnonymousResourceCollection
    {
        $operation = $action->execute($reparto, $cobro, $request->actor(), (string) $request->validated('amount'),
            (string) $request->validated('reason'), $request->idempotencyKey());

        return CustomerMovementResource::collection($operation->movements()->with(['account.customer', 'operation', 'delivery', 'original', 'reversal'])->orderBy('id')->get());
    }

    public function units(ListDeliveryClientsRequest $request, DeliveryLoadUnits $units): JsonResponse
    {
        return response()->json(['data' => $units->catalog(), ...$units->options()]);
    }

    public function productionUnits(ListDeliveryProductionUnitsRequest $request): JsonResponse
    {
        $units = ProductionUnit::query()->where('status', ProductionUnitStatus::Active)
            ->when($request->validated('search'), fn ($query, string $search) => $query->where('name', 'ilike', '%'.$search.'%'))
            ->orderBy('name')->orderBy('id')->limit((int) $request->validated('limit', 1000))->get(['id', 'name']);

        return response()->json(['data' => $units]);
    }

    public function store(StartDeliveryRequest $request, StartDeliveryAction $action, OperationPinVerifier $pinAuth, DeliveryLoadUnits $units): JsonResponse
    {
        $this->confirmDriverPin($request, $pinAuth);
        $delivery = $action->execute(
            $request->actor(),
            $request->attributesForAction(),
            $request->idempotencyKey(),
        );

        return (new DeliveryResource($delivery))->additional(['catalog' => $units->catalog(), ...$units->options()])
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function current(CurrentDeliveriesRequest $request, ListDeliveriesQuery $query): AnonymousResourceCollection
    {
        return DeliveryResource::collection($query->execute($request->filters(), DeliveryStatus::Active));
    }

    public function index(ListDeliveriesRequest $request, ListDeliveriesQuery $query): AnonymousResourceCollection
    {
        return DeliveryResource::collection($query->execute($request->filters()));
    }

    public function show(ShowDeliveryRequest $request, Delivery $reparto, ShowDeliveryQuery $query): DeliveryResource
    {
        return new DeliveryResource($query->execute($reparto));
    }

    public function stop(StoreDeliveryStopRequest $request, Delivery $reparto, RecordDeliveryStopAction $action): DeliveryStopResource|JsonResponse
    {
        $result = $action->execute(
            $reparto,
            $request->actor(),
            $request->attributesForAction(),
            $request->idempotencyKey(),
        );

        return $result instanceof DeliveryOperationReview ? $this->reviewReceipt($result) : new DeliveryStopResource($result);
    }

    public function load(StoreDeliveryLoadRequest $request, Delivery $reparto, AddDeliveryLoadAction $action): DeliveryResource
    {
        return new DeliveryResource($action->execute(
            $reparto,
            $request->actor(),
            $request->attributesForAction(),
            $request->idempotencyKey(),
        ));
    }

    public function correctStop(CorrectDeliveryStopRequest $request, Delivery $reparto, string $entrega, CorrectDeliveryStopAction $action): JsonResponse
    {
        $operation = $action->execute($reparto, (int) $entrega, $request->actor(), $request->attributesForAction(), $request->idempotencyKey());

        return response()->json(['data' => $operation->result]);
    }

    public function locations(StoreDeliveryLocationsRequest $request, Delivery $reparto, PublishDeliveryLocationsAction $action): JsonResponse
    {
        return response()->json([
            'data' => $action->execute($reparto, $request->actor(), $request->attributesForAction()['locations']),
        ]);
    }

    public function close(CloseDeliveryRequest $request, Delivery $reparto, CloseDeliveryAction $action, OperationPinVerifier $pinAuth): DeliveryResource
    {
        $this->confirmDriverPin($request, $pinAuth);

        return new DeliveryResource($action->execute(
            $reparto,
            $request->actor(),
            $request->attributesForAction(),
            $request->idempotencyKey(),
        ));
    }

    public function reconcile(ReconcileDeliveryRequest $request, Delivery $reparto, ReconcileDeliveryAction $action, ShowDeliveryQuery $query): DeliveryResource
    {
        $delivery = $action->execute($reparto, $request->actor(), $request->attributesForAction(), $request->idempotencyKey());

        return new DeliveryResource($query->execute($delivery));
    }

    public function operationReviews(ListDeliveryOperationReviewsRequest $request, Delivery $reparto): AnonymousResourceCollection
    {
        $operations = $reparto->operationReviews()->with(['submission', 'decision'])
            ->when($request->validated('estado'), fn ($query, string $status) => $query->where('status', $status))
            ->latest('id')->paginate($request->integer('per_page', 20))->withQueryString();

        return DeliveryOperationReviewResource::collection($operations);
    }

    public function reviewOperation(ReviewLateDeliveryOperationRequest $request, Delivery $reparto, string $operacion,
        ReviewLateDeliveryOperationAction $action): DeliveryOperationReviewResource
    {
        return new DeliveryOperationReviewResource($action->execute($reparto, $operacion, $request->actor(),
            $request->idempotencyKey(), $request->validated('decision') === 'aprobar', $request->validated('motivo')));
    }

    private function reviewReceipt(DeliveryOperationReview $review): JsonResponse
    {
        return (new DeliveryOperationReviewResource($review))->response()
            ->setStatusCode($review->status === DeliveryOperationReview::PENDING ? Response::HTTP_ACCEPTED : Response::HTTP_OK);
    }

    private function confirmDriverPin(StartDeliveryRequest|CloseDeliveryRequest $request, OperationPinVerifier $pinAuth): void
    {
        $actor = $request->actor();
        $pinAuth->verify($actor, (string) $request->validated('pin'));
    }
}
