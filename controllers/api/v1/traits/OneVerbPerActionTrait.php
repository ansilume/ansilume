<?php

declare(strict_types=1);

namespace app\controllers\api\v1\traits;

use yii\filters\VerbFilter;
use yii\web\MethodNotAllowedHttpException;

/**
 * For an API controller whose actions each take one verb: a VerbFilter
 * with the verbs of actionVerbs(), and its 405 in the API's error shape.
 *
 * The URL rules route the documented paths for each action's verb only;
 * Yii also resolves the undocumented default route of the controller for
 * every verb, where any verb but the action's own answers 405, before
 * authentication, so nothing is written or audited there.
 */
trait OneVerbPerActionTrait
{
    /**
     * The one verb each action takes, by action ID.
     *
     * @return array<string, list<string>>
     */
    abstract protected function actionVerbs(): array;

    public function behaviors(): array
    {
        $behaviors = parent::behaviors();
        // After the content negotiator, so that a 405 is JSON.
        $behaviors['verbs'] = ['class' => VerbFilter::class, 'actions' => $this->actionVerbs()];

        return $behaviors;
    }

    /**
     * The verb filter throws MethodNotAllowedHttpException, which the error
     * handler would render in the framework's shape; answer it in the API's
     * shape instead, as the access rules answer 403. The filter has already
     * set the Allow header to the action's verb, which its message names.
     */
    public function beforeAction($action): bool
    {
        try {
            return parent::beforeAction($action);
        } catch (MethodNotAllowedHttpException $e) {
            \Yii::$app->response->data = $this->error($e->getMessage(), 405);

            return false;
        }
    }
}
