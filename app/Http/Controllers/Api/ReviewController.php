<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Review;
use App\Models\ReviewAnswer;
use App\Models\ReviewQuestion;
use App\Support\Orders\OrderOwnership;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ReviewController extends Controller
{
    /**
     * Get the list of active review questions.
     * Your Next.js app will call this endpoint to dynamically build the review form.
     */
    public function index(Order $order)
    {
        if (!OrderOwnership::ownsOrder($order->id)) {
            return response()->json(['message' => 'You are not authorized to access reviews for this order.'], 403);
        }

        $accountId = (int) getAccountUser()->account_id;

        $questions = ReviewQuestion::forAccount($accountId)
            ->where('is_active', true)
            ->with('options') // Eager load options for questions that have them
            ->get();

        return response()->json(['data' => $questions]);
    }

    /**
     * Store the submitted review data.
     * Your Next.js app will POST the form data to this endpoint.
     */
    public function store(Request $request, Order $order)
    {
        if (!OrderOwnership::ownsOrder($order->id)) {
            return response()->json(['message' => 'You are not authorized to review this order.'], 403);
        }

        $accountId = (int) getAccountUser()->account_id;

        // Dynamically build validation rules from the questions available to this account
        $questions = ReviewQuestion::forAccount($accountId)->where('is_active', true)->get();
        $validationRules = [
            'answers' => 'present|array',
        ];
        foreach ($questions as $question) {
            $validationRules['answers.' . $question->id] = $question->is_required ? 'required' : 'nullable';
        }

        $validator = Validator::make($request->all(), $validationRules, [
            'answers.*.required' => 'The answer for this question is required.'
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Prevent duplicate reviews
        if (Review::where('order_id', $order->id)->exists()) {
            return response()->json(['message' => 'A review for this order has already been submitted.'], 409); // 409 Conflict
        }

        $allowedQuestions = $questions->keyBy('id');

        // Use a database transaction to ensure all data is saved or none at all
        try {
            $review = DB::transaction(function () use ($request, $order, $allowedQuestions) {
                $review = Review::create([
                    'order_id' => $order->id,
                    'user_id'  => Auth::id(), // Assumes the user is authenticated
                ]);

                foreach ($request->input('answers', []) as $questionId => $answerValue) {
                    $question = $allowedQuestions->get((int) $questionId);
                    if (!$question) {
                        continue;
                    }

                    $isEmpty = $answerValue === null
                        || $answerValue === ''
                        || (is_array($answerValue) && count($answerValue) === 0);

                    if (!$question->is_required && $isEmpty) {
                        continue;
                    }

                    // For multiselect answers, the value will be an array. We'll store it as JSON.
                    $storedValue = is_array($answerValue) ? json_encode($answerValue) : $answerValue;

                    ReviewAnswer::create([
                        'review_id'          => $review->id,
                        'review_question_id' => $question->id,
                        'answer_value'       => $storedValue,
                    ]);
                }
                return $review;
            });

            return response()->json([
                'message'   => 'Thank you for your review!',
                'review_id' => $review->id
            ], 201); // 201 Created

        } catch (\Exception $e) {
            // Log the error and return a generic server error
            report($e);
            return response()->json(['message' => 'An unexpected error occurred.'], 500);
        }
    }
}
