<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ReviewQuestion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ReviewQuestionController extends Controller
{
    /**
     * Display a listing of the review questions.
     */
    public function index()
    {
        $accountId = (int) getAccountUser()->account_id;
        $questions = ReviewQuestion::forAccount($accountId)->with('options')->orderBy('id')->get();
        return response()->json(['data' => $questions]);
    }

    /**
     * Store a newly created review question in storage.
     */
    public function store(Request $request)
    {
        $accountId = (int) getAccountUser()->account_id;

        $validator = Validator::make($request->all(), [
            'text' => 'required|string|max:255',
            'type' => 'required|string|in:stars,multiselect,text',
            'is_active' => 'required|boolean',
            'is_required' => 'sometimes|boolean',
            'options' => 'nullable|array|required_if:type,multiselect',
            'options.*.label' => 'required|string|max:255',
            'options.*.value' => 'required|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $question = DB::transaction(function () use ($request, $accountId) {
            $question = ReviewQuestion::create([
                'account_id' => $accountId,
                'text' => $request->input('text'),
                'type' => $request->input('type'),
                'is_active' => $request->boolean('is_active'),
                'is_required' => $request->boolean('is_required', true),
            ]);

            if ($request->type === 'multiselect' && $request->has('options')) {
                $question->options()->createMany($request->options);
            }
            return $question;
        });

        return response()->json(['data' => $question->load('options'), 'message' => 'Question created successfully.'], 201);
    }

    /**
     * Display the specified review question.
     */
    public function show(ReviewQuestion $reviewQuestion)
    {
        $accountId = (int) getAccountUser()->account_id;

        if ($reviewQuestion->account_id !== null && (int) $reviewQuestion->account_id !== $accountId) {
            return response()->json(['message' => 'Question not found.'], 404);
        }

        return response()->json(['data' => $reviewQuestion->load('options')]);
    }

    /**
     * Update the specified review question in storage.
     */
    public function update(Request $request, ReviewQuestion $reviewQuestion)
    {
        $accountId = (int) getAccountUser()->account_id;

        if ($reviewQuestion->account_id === null || (int) $reviewQuestion->account_id !== $accountId) {
            return response()->json(['message' => 'You are not authorized to modify this question.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'text' => 'required|string|max:255',
            'type' => 'required|string|in:stars,multiselect,text',
            'is_active' => 'required|boolean',
            'is_required' => 'sometimes|boolean',
            'options' => 'nullable|array|required_if:type,multiselect',
            'options.*.id' => 'nullable|integer|exists:review_question_options,id',
            'options.*.label' => 'required|string|max:255',
            'options.*.value' => 'required|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        DB::transaction(function () use ($request, $reviewQuestion) {
            $data = $request->only(['text', 'type', 'is_active']);
            if ($request->has('is_required')) {
                $data['is_required'] = $request->boolean('is_required');
            }
            $reviewQuestion->update($data);

            if ($request->type === 'multiselect') {
                $optionIdsToKeep = [];
                
                if ($request->has('options')) {
                    foreach ($request->options as $optionData) {
                        if (isset($optionData['id'])) {
                            $option = $reviewQuestion->options()->find($optionData['id']);
                            if ($option) {
                                $option->update($optionData);
                                $optionIdsToKeep[] = $option->id;
                            }
                        } else {
                            $newOption = $reviewQuestion->options()->create($optionData);
                            $optionIdsToKeep[] = $newOption->id;
                        }
                    }
                }
                
                $reviewQuestion->options()->whereNotIn('id', $optionIdsToKeep)->delete();
            } else {
                $reviewQuestion->options()->delete();
            }
        });

        return response()->json(['data' => $reviewQuestion->load('options'), 'message' => 'Question updated successfully.']);
    }

    /**
     * Remove the specified review question from storage.
     */
    public function destroy(ReviewQuestion $reviewQuestion)
    {
        $accountId = (int) getAccountUser()->account_id;

        if ($reviewQuestion->account_id === null || (int) $reviewQuestion->account_id !== $accountId) {
            return response()->json(['message' => 'You are not authorized to delete this question.'], 403);
        }

        $reviewQuestion->delete();
        return response()->json(null, 204);
    }
}
