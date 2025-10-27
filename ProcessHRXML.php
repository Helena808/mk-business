<?php

namespace HiHub\Sync\ZUP\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;

use Illuminate\Database\Eloquent\Model;
use HiHub\Core\Workspaces\Models\Workspace;
use App\Models\User;
use HiHub\Core\Departments\Models\Department;
use HiHub\Core\Departments\Models\Position;
use HiHub\Core\Departments\Models\WorkerCard;

use HiHub\Core\Departments\Events\UserAttachedToDepartment;
use HiHub\Core\Departments\Events\UserAttachedToPosition;

use Laravel\Socialite\Facades\Socialite;
use HiHub\Core\ACL\Facades\ACL as ACLManager;


class ProcessHRXML extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'hihub-sync-zup:process-hr-xml';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Start import users and orgstructure from hr-xml file';

    protected string $disk;
    protected string $directory;
    protected Workspace $root_workspace;
    protected string $root_organisation_id;
    protected string $company_external_id;
    protected string $company_hihub_id;

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $this->setConfigs();
        $this->clearOldProcessedFiles();

        $files = ACLManager::scope()->onceTo(null, function () {
            return Storage::disk($this->disk)->files($this->directory);
        });
        if (!count($files))
            throw new \RuntimeException('XML files missing');

        DB::transaction(function () use ($files) {
            $this->info("--- Start import from hr-xml files.  DB transaction opened. ---");
            \Log::info("--- Start import from hr-xml files.  DB transaction opened. ---");

            foreach ($files as $file) {
                $this->info("Processing file: {$file}");
                \Log::info("Processing file: {$file}");
                $this->info("PATH = ".Storage::disk($this->disk)->path($file));

                $this->processFile($file);

                $this->moveProcessedFile($file);
            }
        });
        $this->info("--- Finished import from hr-xml files. DB transaction closed. ---");
        \Log::info('--- Finished import from hr-xml files. DB transaction closed. ---');
    }

    private function setConfigs(): void
    {
        $this->info('--- Start setting config for import from hr-xml files ---');
        \Log::info('--- Start setting config for import from hr-xml files ---');
        $this->disk = config('hihub.zup_sync.files_location.disk');
        $this->directory = config('hihub.zup_sync.files_location.directory');

        $this->setScopeOnRootWorkspace();
        $this->setRootOrganisation();
    }

    private function setScopeOnRootWorkspace(): void
    {
        if ($default_root_workspace_id = config("hihub.workspaces.default_root"))
            $this->root_workspace = Workspace::find($default_root_workspace_id);
        else
            throw new \RuntimeException('BOX_ROOT_WORKSPACE_ID is not defined');

        if (!$this->root_workspace)
            throw new \RuntimeException('Root workspace not exists');

        ACLManager::scope()->to($this->root_workspace);
    }

    private function setRootOrganisation(): void
    {
        if ($root_organisation_id = config("hihub.zup_sync.root_organisation_id"))
            $this->root_organisation_id = Department::find($root_organisation_id)->getKey();
        else
            throw new \RuntimeException('ZUP_ROOT_ORGANISATION_ID is not defined');

        if (!$this->root_organisation_id)
            throw new \RuntimeException('Root organisation not exists');
    }

    private function clearOldProcessedFiles(): void
    {
        try {
            $processedDirectory = $this->directory . '/processed';
            // Turn off scope on workspace to find directory in /application/storage/app/hr-xml/
            // not in /application/storage/app/hh_workspace_<id>/hr-xml/
            ACLManager::scope()->onceTo(null, function () use ($processedDirectory) {
                return Storage::disk($this->disk)->deleteDirectory($processedDirectory);
            });
            $this->info("Directory processed deleted.");
        } catch (\Exception $e) {
            $this->info("Cant delete 'processed' directory with previous files. Go on sync...");
            \Log::error("Cant delete 'processed' directory with previous files. Go on sync...");
        }
    }

    private function moveProcessedFile($file): void
    {
        $processedDirectory = $this->directory . '/processed';
        // Turn off scope on workspace to find file in /application/storage/app/hr-xml/
        // not in /application/storage/app/hh_workspace_<id>/hr-xml/
        ACLManager::scope()->onceTo(null, function () use ($file, $processedDirectory) {
            return Storage::disk($this->disk)->move($file, $processedDirectory . '/' . basename($file));
        });
        $this->info("File $file moved to processed directory.");
    }

    private function processFile(string $file): void
    {
        // Turn off scope on workspace to find file in /application/storage/app/hr-xml/
        // not in /application/storage/app/hh_workspace_<id>/hr-xml/
        $xmlContent = ACLManager::scope()->onceTo(null, function () use ($file) {
            return Storage::disk($this->disk)->get($file);
        });

        // Удаляем BOM, если есть
        if (substr($xmlContent, 0, 3) === "\xEF\xBB\xBF") {
            $xmlContent = substr($xmlContent, 3);
        }

        // Загружаем XML в объект
        $xmlObject = simplexml_load_string($xmlContent);
        if ($xmlObject === false)
            throw new \RuntimeException('Error while loading XML');

        // Конвертируем объект SimpleXML в массив
        $dataArray = json_decode(json_encode($xmlObject), true);

    // Обработка данных
        // 1. Получение идентификатора организации и поиск соответствующего Department
        $company_external_id = $dataArray['Классификатор']['Ид'];
        if (!$company_external_id)
            throw new \RuntimeException('Error while reading id of Company');

        $company = $this->defineCompany($company_external_id, $dataArray['Классификатор'][config('hihub.zup_sync.mapping.company_name')]);
        if (!$company->is_company) {
            throw new \RuntimeException('Company has not correct attribute "is_company"');
        }
        $this->company_external_id = $company_external_id;
        $this->company_hihub_id = $company->getKey();

        // 2. Импорт департаментов
        if (
            array_key_exists('Классификатор', $dataArray) &&
            $dataArray['Классификатор']['Наименование'] === 'Классификатор организационной структуры компании'
        ) {
            // Проверяем, есть ли подразделения
            if (isset($dataArray['Классификатор']['Подразделения']) && !empty($dataArray['Классификатор']['Подразделения']['Подразделение'])) {
                $this->info("Import departments structure...");
                // Root department - child of current company
                $stack[] = $dataArray['Классификатор']['Подразделения']['Подразделение'];
                $stack[0]['parent_id'] = $this->company_hihub_id;

                // Обработка стека
                while (!empty($stack)) {
                    // Извлекаем последний элемент
                    $currentDepartment = array_pop($stack);

                    // Преобразуем атрибуты
                    $externalId = (string) $currentDepartment['Ид'];
                    $department_title = (string) $currentDepartment['Наименование'];
                    $parent_id = $currentDepartment['parent_id'] ?? null;

                    // Ищем департамент по 'Ид', если он уже есть
                    $department_external_id = $this->company_external_id.'|'.$externalId;
                    $department = $this->getEntityByExternalCode(Department::class, $department_external_id);

                    // Руководитель департамента
                    $head_external_id = $currentDepartment[config('hihub.zup_sync.mapping.department_head_ad_login')] ?? null;
                    $head = $head_external_id ? $this->getEntityByExternalCode(User::class, $head_external_id) : null;

                    // Обновляем существующий департамент
                    if ($department) {
                        $department = $this->checkAndRestoreEntity($department);

                        if ($department->parent_id !== $parent_id)
                            $department = $department->setNewParent($parent_id);

                        if ($department->title !== $department_title)
                            $department->title = $department_title;

                        if (isset($head) && $department->head_id !== $head->getKey())
                            $department->head()->associate($head);

                        if ($department->isDirty())
                            $department->save();

                    } else {
                        // Создаём новый департамент
                        $department = $this->createDepartment($department_external_id, $department_title, false, $parent_id, $head);
                    }

                    // Добавляем дочерние подразделения в стек, если они есть
                    if (array_key_exists('Подразделения', $currentDepartment)) {
                        $departments_array = isset($currentDepartment['Подразделения']['Подразделение']['Ид']) ?
                            [$currentDepartment['Подразделения']['Подразделение']] :
                            $currentDepartment['Подразделения']['Подразделение'];

                        foreach ($departments_array as $childDepartment) {
                            // Устанавливаем parent_id для дочерних элементов
                            $childDepartment['parent_id'] = $department->getKey();
                            // Добавляем дочерние подразделения в стек
                            $stack[] = $childDepartment;
                        }
                    }

                }
                $this->info("Import departments structure FINISHED");
            }
        }

        // 3. Импорт пользователей
        $this->info("Import Users...");
        /* ... */

        $this->info("Import users FINISHED");
    }

    /**
     * GENERAL METHODS
     */
    private function getEntityByExternalCode(
        string $class,
        string $external_id,
        bool $withTrashed = true,
        ?string $email = null
    ): Department|Position|User|null
    {
        if ($class === Position::class) {
            $query = Position::where('code', $external_id);
            if ($withTrashed)
                $query->withTrashed();
            return $query->first();
        } else {
            $entity = App::make($class);
            $model = Socialite::getExternalLinkManager("zup") /* hihub-core-auth/src/Support/ExternalLinkManager */
                ->to($entity)->get($external_id, $withTrashed);
            if ($class === User::class && !$model && $email)
                $model = User::where('email', $email)->first();

            return $model;
        }
    }

    private function checkAndRestoreEntity(Department|Position $entity): Department|Position
    {
        if ($entity->trashed())
            $entity->restore();
        return $entity;
    }

    private function checkAndSaveEntityExternalId(Model $entity, ?string $external_id, $need_check = false): void
    {
        if ($need_check) {
            $existed_links = Socialite::getExternalLinkManager("zup")->to($entity)->links();
            if (!count($existed_links))
                Socialite::getExternalLinkManager("zup")->to($entity)->link($external_id);
            else if ($existed_links[0] !== $external_id) {
                throw new \RuntimeException("User founded only by email $entity->email and which we want to update already has DIFFERENT ad_login: ".
                                            $entity->name . " " .
                                            $entity->last_name . ", Current ad_login: " .
                                            $existed_links[0] . ", New ad_login: " .
                                            $external_id);
            }

        } else
            Socialite::getExternalLinkManager("zup")->to($entity)->link($external_id);

    }


    /**
     * DEPARTMENT METHODS
     */
    private function defineCompany(string $company_external_id, string $department_title): Department
    {
        if ($department = $this->getEntityByExternalCode(Department::class, $company_external_id))
            return $this->checkAndRestoreEntity($department);
        else
            return $this->createDepartment($company_external_id, $department_title, true, $this->root_organisation_id);
    }

    private function createDepartment(
        string $external_id,
        string $title,
        bool $is_company = false,
        ?int $parent_id = null,
        ?User $head = null
    ): Department
    {
        $department = Department::create([
             'title' => $title,
             'is_company' => $is_company,
             'parent_id' => $parent_id,
         ]);
        if ($head) $department->head()->associate($head);
        $this->checkAndSaveEntityExternalId($department, $external_id);
        return $department;
    }
}
