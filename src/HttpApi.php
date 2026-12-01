<?php

declare(strict_types=1);

namespace PeopleSuite;

use PDOException;

final class HttpApi
{
    private const SESSION_LIFETIME = 28800;

    private readonly Operations $operations;
    private readonly Accounts $accounts;
    private readonly Organization $organization;
    private readonly Recruitment $recruitment;
    private readonly Employment $employment;
    private readonly WorkforceAccess $workforce;
    private readonly Onboarding $onboarding;
    private readonly Attendance $attendance;
    private readonly AttendanceImports $attendanceImports;
    private readonly AttendanceCertifications $attendanceCertifications;
    private readonly Leave $leave;
    private readonly Payroll $payroll;
    private readonly PayrollAdjustments $payrollAdjustments;
    private readonly PayrollInquiries $payrollInquiries;
    private readonly PayrollCosts $payrollCosts;
    private readonly Performance $performance;
    private readonly EmployeeServices $employeeServices;
    private readonly Offboarding $offboarding;

    public function __construct(private readonly Database $db)
    {
        $this->accounts = new Accounts($db);
        $this->operations = $operations = new Operations($db);
        $this->organization = new Organization($db, $operations);
        $this->recruitment = new Recruitment($db, $operations, $this->organization);
        $this->employment = new Employment($db, $operations, $this->organization);
        $this->workforce = new WorkforceAccess($db, $operations);
        $this->onboarding = new Onboarding($db, $operations, $this->organization, $this->recruitment, $this->employment, $this->workforce);
        $this->attendance = new Attendance($db, $operations, $this->workforce);
        $this->attendanceImports = new AttendanceImports($db, $operations, $this->attendance);
        $this->attendanceCertifications = new AttendanceCertifications($db, $operations, $this->workforce, $this->attendance);
        $this->leave = new Leave($db, $operations, $this->workforce);
        $this->payrollAdjustments = new PayrollAdjustments($db, $operations);
        $this->payroll = new Payroll(
            $db, $operations, $this->attendance, $this->attendanceCertifications, new PayrollCalculator(), $this->payrollAdjustments,
        );
        $this->payrollInquiries = new PayrollInquiries($db, $operations, $this->payroll, $this->workforce);
        $this->payrollCosts = new PayrollCosts($db);
        $this->performance = new Performance($db, $operations, $this->workforce);
        $this->employeeServices = new EmployeeServices($db, $operations, $this->workforce);
        $this->offboarding = new Offboarding($db, $operations, $this->employment, $this->workforce);
    }

    public function handle(string $method, string $path): array
    {
        if ($method === 'GET' && $path === '/healthz') {
            $ready = (new Schema($this->db))->ready();
            return [$ready ? 200 : 503, ['ready' => $ready]];
        }

        if ($path==='/internal-moves') {
            if ($method!=='POST') throw new BusinessError(405,'method_not_allowed');
            $company=Input::integer($_GET['company_id'] ?? null,'company_id');
            $path='/api/companies/'.$company.'/talent/moves';
        }

        if (!str_starts_with($path, '/api/')) {
            throw new BusinessError(404, 'route_not_found');
        }

        $this->startSession();
        if ($method === 'GET' && $path === '/api/session') {
            $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
            return [200, [
                'csrf_token' => $_SESSION['csrf'],
                'authenticated' => $this->hasSession(),
            ]];
        }

        $input = [];
        if ($method === 'POST') {
            if (!hash_equals((string) ($_SESSION['csrf'] ?? ''), (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))
                || !isset($_SESSION['csrf'])) {
                throw new BusinessError(403, 'invalid_csrf_token');
            }
            $input = $this->body();
        }

        if ($method === 'POST' && $path === '/api/login') {
            $actor = $this->accounts->authenticate(
                Input::text($input['group'] ?? null, 'group', 48),
                Input::text($input['email'] ?? null, 'email', 254),
                is_string($input['password'] ?? null) ? $input['password'] : '',
            );
            session_regenerate_id(true);
            $_SESSION = [
                'group_id' => $actor->groupId, 'account_id' => $actor->accountId,
                'expires_at' => time() + self::SESSION_LIFETIME, 'csrf' => bin2hex(random_bytes(32)),
            ];
            return [200, [
                'group_id' => $actor->groupId, 'account_id' => $actor->accountId, 'csrf_token' => $_SESSION['csrf'],
            ]];
        }

        if (!$this->hasSession()) {
            throw new BusinessError(401, 'login_required');
        }
        $actor = $this->accounts->session((int) $_SESSION['group_id'], (int) $_SESSION['account_id']);
        if ($method === 'POST' && $path === '/api/logout') {
            session_regenerate_id(true);
            $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
            return [200, ['csrf_token' => $_SESSION['csrf']]];
        }
        session_write_close();

        try {
            return $this->route($method, $path, $actor, $input);
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? null) === 1062) {
                throw new BusinessError(409, 'duplicate_business_key');
            }
            if (in_array($error->errorInfo[1] ?? null, [1205, 1213], true)) {
                throw new BusinessError(409, 'write_retry_required');
            }
            throw $error;
        }
    }

    private function route(string $method, string $path, Access $actor, array $input): array
    {
        if ($method === 'GET' && in_array($path, ['/api/payroll/department-costs', '/api/payroll/department-costs.csv'], true)) {
            $report = $this->payrollCosts->forPeriod($actor, $_GET['period_start'] ?? null);
            return str_ends_with($path, '.csv') ? $this->groupCostDownload($actor, $report) : [200, $report];
        }
        if ($method === 'GET' && $path === '/api/companies') {
            return [200, ['companies' => $this->companies($actor)]];
        }
        if ($method === 'GET' && $path === '/api/workspace') {
            return [200, $this->workspace($actor)];
        }
        if ($method === 'POST' && $path === '/api/companies') {
            return [201, $this->organization->createCompany(
                $actor,
                Input::code($input['code'] ?? null, 'code'),
                Input::text($input['name'] ?? null, 'name', 160),
                Input::text($input['timezone'] ?? null, 'timezone', 64),
                Input::text($input['currency'] ?? null, 'currency', 3),
            )];
        }
        if ($method === 'POST' && $path === '/api/accounts') {
            $actor->administrator();
            return [201, ['account_id' => $this->accounts->createAccount(
                $actor->groupId,
                Input::text($input['email'] ?? null, 'email', 254),
                Input::text($input['display_name'] ?? null, 'display_name', 160),
                is_string($input['password'] ?? null) ? $input['password'] : '',
            )]];
        }
        if (!preg_match('#^/api/companies/([0-9]{1,19})/(.+)$#D', $path, $match)) {
            throw new BusinessError(404, 'route_not_found');
        }
        $company = Input::integer($match[1], 'company_id');
        $resource = $match[2];
        if ($method==='GET' && $resource==='workforce/movements') {
            return [200,(new MovementReport($this->db))->month($actor,$company,Input::date($_GET['period'] ?? null,'period'))];
        }
        if ($method==='GET' && $resource==='workforce/scenarios') {
            return [200,(new WorkforcePlans($this->db,$this->operations))->register($actor,$company,Input::integer($_GET['after'] ?? 0,'after',0))];
        }
        if ($method === 'POST' && $resource === 'workforce/scenarios') {
            if (isset($input['csv'])) {
                $actor->company($company,'hr');
                $csv = Input::text($input['csv'],'csv',65000);
                $stream = fopen('php://temp','w+');
                try {
                    fwrite($stream,$csv);
                    rewind($stream);
                    $input['entries'] = WorkforcePlans::readCsv($stream);
                } finally {
                    fclose($stream);
                }
                unset($input['csv']);
            }
            return [201,(new WorkforcePlans($this->db,$this->operations))->publish($actor,$company,$this->requestKey(),$input)];
        }
        if ($method==='GET' && preg_match('#^workforce/scenarios/([0-9]+)/variance$#D',$resource,$plan)) {
            $other=isset($_GET['compare'])?Input::integer($_GET['compare'],'compare'):null;
            return [200,(new WorkforcePlans($this->db,$this->operations))->comparison($actor,$company,Input::integer($plan[1],'scenario_id'),$other)];
        }
        if ($method === 'GET' && preg_match('#^workforce/scenarios/([0-9]+)$#D',$resource,$plan)) {
            return [200,(new WorkforcePlans($this->db,$this->operations))->detail($actor,$company,Input::integer($plan[1],'scenario_id'))];
        }
        if (str_starts_with($resource,'talent/')) {
            return $this->talent($actor,$company,$method,substr($resource,7),$input);
        }
        if (str_starts_with($resource,'workforce/budget')) {
            $budget = new WorkforceBudgets($this->db,$this->operations);
            if ($resource==='workforce/budgets') {
                if ($method==='GET') {
                    return [200,$budget->board($actor,$company,Input::integer($_GET['after'] ?? 0,'after',0))];
                }
                if ($method==='POST') {
                    return [201,$budget->submit($actor,$company,$this->requestKey(),$input)];
                }
            }
            if ($method==='POST' && $resource==='workforce/budget-limits') {
                return [200,$budget->limits($actor,$company,$this->requestKey(),$input)];
            }
            if ($method==='POST' && $resource==='workforce/budget-managers') {
                return [200,$budget->assign($actor,$company,$this->requestKey(),$input)];
            }
            if (preg_match('#^workforce/budgets/([0-9]+)(?:/(review|approve|return|revise))?$#D',$resource,$route)) {
                $id = Input::integer($route[1],'request_id');
                if ($method==='GET' && !isset($route[2])) {
                    return [200,$budget->detail($actor,$company,$id)];
                }
                if ($method==='POST' && isset($route[2])) {
                    return [200,$budget->change($actor,$company,$id,$route[2],$this->requestKey(),$input)];
                }
            }
        }
        if ($method === 'GET' && $resource === 'departments') {
            return [200, ['departments' => $this->organization->departments(
                $actor, $company, Input::date($_GET['on'] ?? null, 'on'),
            )]];
        }
        if ($resource==='rosters' || str_starts_with($resource,'rosters/')) {
            $rosters=new StoreRosters($this->db,$this->operations);
            $staff=new StoreStaff($this->db,$this->operations);
            $schedule=new StoreScheduling($this->db,$this->operations);
            $exchange=new StoreExchanges($this->db,$this->operations);
            if ($method==='GET' && $resource==='rosters/directory') {
                return [200,(new StoreDirectory($this->db))->week($actor,$company,Input::date($_GET['week_start']??null,'week_start'))];
            }
            if (preg_match('#^rosters/shifts/([1-9][0-9]{0,18})/(hours|correct|approve-hours)$#D',$resource,$route)) {
                $hours=new StoreHours($this->db,$this->operations);
                $shift=Input::integer($route[1],'shift_id');
                if ($method==='GET' && $route[2]==='hours') {return [200,$hours->view($actor,$company,$shift)];}
                if ($method==='POST' && $route[2]==='correct') {return [201,$hours->correct($actor,$company,$shift,$this->requestKey(),$input)];}
                if ($method==='POST' && $route[2]==='approve-hours') {return [200,$hours->approve($actor,$company,$shift,$this->requestKey(),$input)];}
            }
            if ($method==='POST' && $resource==='rosters/rates') {
                return [201,(new StoreCosting($this->db))->rate($actor,$company,$this->requestKey(),$input)];
            }
            if ($method==='GET' && $resource==='rosters/costs') {
                return [200,(new StoreCosting($this->db))->month($actor,$company,Input::date($_GET['period_start']??null,'period_start'))];
            }
            if ($method==='POST' && preg_match('#^rosters/reviews/([1-9][0-9]{0,18})/post$#D',$resource,$route)) {
                return [200,(new StoreCosting($this->db))->post($actor,$company,Input::integer($route[1],'review_id'),$this->requestKey())];
            }
            if ($method==='GET' && $resource==='rosters/vacancies') {return [200,['slots'=>$exchange->vacancies($actor,$company,Input::integer($_GET['employment_id']??null,'employment_id'),Input::date($_GET['week_start']??null,'week_start'))]];}
            if ($method==='POST' && preg_match('#^rosters/slots/([1-9][0-9]{0,18})/(release|claim)$#D',$resource,$route)) {
                $id=Input::integer($route[1],'slot_id');$key=$this->requestKey();
                return [200,$route[2]==='release'?$exchange->release($actor,$company,$id,$key,$input):$exchange->claim($actor,$company,$id,$key,Input::integer($input['employment_id']??null,'employment_id'))];
            }
            if ($method==='GET' && $resource==='rosters/mine') {return [200,['slots'=>$schedule->mine($actor,$company,Input::date($_GET['week_start']??null,'week_start'))]];}
            if ($method==='POST' && $resource==='rosters/availability') {return [200,$staff->available($actor,$company,$this->requestKey(),$input)];}
            if ($method==='POST' && $resource==='rosters/loans') {return [201,$staff->offer($actor,$company,$this->requestKey(),$input)];}
            if ($method==='POST' && preg_match('#^rosters/loans/([1-9][0-9]{0,18})/(approve|revoke)$#D',$resource,$route)) {
                return [200,$staff->decide($actor,$company,Input::integer($route[1],'loan_id'),$route[2],$this->requestKey())];
            }
            if ($method==='POST' && $resource==='rosters/managers') {return [200,$rosters->grant($actor,$company,$this->requestKey(),$input)];}
            if ($method==='POST' && $resource==='rosters') {return [201,$rosters->open($actor,$company,$this->requestKey(),$input)];}
            if (preg_match('#^rosters/([1-9][0-9]{0,18})(?:/(demand|slot|generate|publish))?$#D',$resource,$route)) {
                $id=Input::integer($route[1],'roster_id');
                if ($method==='GET' && !isset($route[2])) {return [200,$rosters->board($actor,$company,$id)];}
                if ($method==='POST' && isset($route[2])) {
                    $key=$this->requestKey();
                    return [200,match ($route[2]) {
                        'demand'=>$rosters->demand($actor,$company,$id,$key,$input),
                        'slot'=>$schedule->save($actor,$company,$id,$key,$input),
                        'generate'=>$schedule->generate($actor,$company,$id,$key,Input::integer($input['version']??null,'version')),
                        'publish'=>$schedule->publish($actor,$company,$id,$key,Input::integer($input['version']??null,'version')),
                    }];
                }
            }
            throw new BusinessError(404,'route_not_found');
        }
        if (str_starts_with($resource, 'onboarding/')) {
            return $this->onboardingRoute($method, substr($resource, strlen('onboarding/')), $actor, $company, $input);
        }
        if ($method === 'GET' && $resource === 'positions') {
            $on = Input::date($_GET['on'] ?? null, 'on');
            $after = Input::integer($_GET['after'] ?? 0, 'after', 0);
            $withHeadcount = Input::integer($_GET['with_headcount'] ?? 0, 'with_headcount', 0, 1) === 1;
            return [200, ['positions' => $withHeadcount
                ? $this->organization->positionsWithHeadcount($actor, $company, $on, $after)
                : $this->organization->positions($actor, $company, $on, $after),
            ]];
        }
        if ($method === 'GET' && $resource === 'employments') {
            return [200, ['employments' => $this->employment->directory(
                $actor, $company, Input::integer($_GET['after'] ?? 0, 'after', 0),
            )]];
        }
        if ($method === 'POST' && $resource === 'roles') {
            return [200, $this->organization->grantRole(
                $actor, $company, Input::integer($input['account_id'] ?? null, 'account_id'),
                Input::text($input['role'] ?? null, 'role', 24),
            )];
        }
        if ($method === 'POST' && in_array($resource, ['departments', 'positions'], true)) {
            $key = $this->requestKey();
            $result = $resource === 'departments'
                ? $this->organization->createDepartment($actor, $company, $key, $input)
                : $this->organization->createPosition($actor, $company, $key, $input);
            return [201, $result];
        }
        if ($method === 'GET' && $resource === 'legal-transfers') {
            $after = Input::integer($_GET['after'] ?? 0, 'after', 0);
            $state = Input::text($_GET['state'] ?? 'pending', 'state', 16);
            return [200, ['incoming' => $this->employment->incomingTransfers($actor, $company, $after, $state)]];
        }
        if ($method === 'GET' && preg_match('#^legal-transfers/([0-9]{1,19})$#D', $resource, $match)) {
            return [200, $this->employment->incomingTransfer($actor, $company, Input::integer($match[1], 'transfer_id'))];
        }
        if ($method === 'POST' && preg_match('#^legal-transfers/([0-9]{1,19})/accept$#D', $resource, $match)) {
            return [200, $this->employment->acceptLegalTransfer(
                $actor, $company, Input::integer($match[1], 'transfer_id'), $this->requestKey(), $input,
            )];
        }
        if (str_starts_with($resource, 'attendance/')) {
            return $this->attendanceRoute($method, $resource, $actor, $company, $input);
        }
        if (str_starts_with($resource, 'payroll/')) {
            return $this->payrollRoute($method, $resource, $actor, $company, $input);
        }
        if (str_starts_with($resource, 'performance/')) {
            return $this->performanceRoute($method, $resource, $actor, $company, $input);
        }
        if (str_starts_with($resource, 'employee/')) {
            return $this->employeeRoute($method, $resource, $actor, $company, $input);
        }
        if ($resource === 'offboarding' || str_starts_with($resource, 'offboarding/')) {
            return $this->offboardingRoute($method, $resource, $actor, $company, $input);
        }
        if (preg_match('#^employments/([0-9]{1,19})/(account|manager|shifts|attendance-certifications|leave(?:/.*)?)$#D', $resource, $match)) {
            return $this->workforceRoute($method, $match[2], $actor, $company, Input::integer($match[1], 'employment_id'), $input);
        }
        if (preg_match('#^employments/([0-9]{1,19})(?:/(contracts|transfers|transfer-impact|legal-transfers))?$#D', $resource, $match)) {
            $id = Input::integer($match[1], 'employment_id');
            return match ($method . '/' . ($match[2] ?? '')) {
                'GET/' => [200, array_key_exists('on', $_GET)
                    ? $this->employment->assignmentOn($actor, $company, $id, Input::date($_GET['on'], 'on'))
                    : $this->employment->history($actor, $company, $id)],
                'POST/contracts' => [200, $this->employment->renew($actor, $company, $id, $this->requestKey(), $input)],
                'POST/transfers' => [200, $this->employment->transfer($actor, $company, $id, $this->requestKey(), $input)],
                'GET/transfer-impact' => [200, $this->employment->transferImpact(
                    $actor, $company, $id, Input::integer($_GET['assignment_id'] ?? null, 'assignment_id'),
                    Input::text($_GET['kind'] ?? null, 'kind', 12), Input::integer($_GET['after'] ?? 0, 'after', 0),
                )],
                'GET/legal-transfers' => [200, ['outgoing' => $this->employment->outgoingTransfers(
                    $actor, $company, $id, Input::integer($_GET['after'] ?? 0, 'after', 0),
                )]],
                'POST/legal-transfers' => [200, $this->employment->requestLegalTransfer(
                    $actor, $company, $id, $this->requestKey(), $input,
                )],
                default => throw new BusinessError(404, 'route_not_found'),
            };
        }
        if (!preg_match('#^positions/([0-9]{1,19})/(.+)$#D', $resource, $match)) {
            throw new BusinessError(404, 'route_not_found');
        }
        return $this->position($method, $match[2], $actor, $company, Input::integer($match[1], 'position_id'), $input);
    }

    private function companies(Access $actor): array
    {
        return $this->db->rows(
            'SELECT c.id, c.code, c.name, c.timezone, c.currency
             FROM companies c WHERE c.group_id=? AND (
                EXISTS (SELECT 1 FROM company_roles r WHERE r.group_id=c.group_id AND r.company_id=c.id AND r.account_id=?)
                OR EXISTS (SELECT 1 FROM group_administrators a WHERE a.group_id=c.group_id AND a.account_id=?)
                OR EXISTS (SELECT 1 FROM archived_employment_access x WHERE x.group_id=c.group_id AND x.company_id=c.id AND x.account_id=?)
             ) ORDER BY c.code, c.id',
            [$actor->groupId, $actor->accountId, $actor->accountId, $actor->accountId],
        );
    }

    private function workspace(Access $actor): array
    {
        $scope = [$actor->groupId, $actor->accountId];
        $principal = $this->db->row(
            'SELECT a.id AS account_id, a.display_name, g.code AS group_code, g.name AS group_name
             FROM accounts a JOIN hcm_groups g ON g.id=a.group_id WHERE a.group_id=? AND a.id=?',
            $scope,
        );
        $roles = [];
        foreach ($this->db->rows('SELECT company_id, role FROM company_roles WHERE group_id=? AND account_id=? ORDER BY role', $scope) as $row) {
            $roles[$row['company_id']][] = $row['role'];
        }
        $archive = array_fill_keys(array_column($this->db->rows(
            'SELECT DISTINCT company_id FROM archived_employment_access WHERE group_id=? AND account_id=?',
            $scope,
        ), 'company_id'), true);
        $companies = $this->companies($actor);
        foreach ($companies as &$company) {
            $company['roles'] = $roles[$company['id']] ?? [];
            $company['archive'] = $archive[$company['id']] ?? false;
        }
        unset($company);
        return [...$principal, 'group_admin' => $actor->isAdministrator(), 'companies' => $companies];
    }

    private function payrollRoute(string $method, string $resource, Access $actor, int $company, array $input): array
    {
        if ($method === 'GET' && $resource === 'payroll/rules') {
            return [200, ['rules' => $this->payroll->rules($actor, $company, Input::integer($_GET['after'] ?? 0, 'after', 0))]];
        }
        if ($method === 'GET' && $resource === 'payroll/runs') {
            return [200, ['runs' => $this->payroll->runs($actor, $company, Input::integer($_GET['after'] ?? 0, 'after', 0))]];
        }
        if ($method === 'POST' && $resource === 'payroll/rules') {
            return [201, $this->payroll->createRule($actor, $company, $this->requestKey(), $input)];
        }
        if ($method === 'POST' && $resource === 'payroll/runs') {
            return [201, $this->payroll->createRun($actor, $company, $this->requestKey(), $input)];
        }
        if ($method === 'GET' && preg_match('#^payroll/payslips/([0-9]{1,19})(\.csv)?$#D', $resource, $match)) {
            $id = Input::integer($match[1], 'payslip_id');
            $payslip = $this->payroll->payslip($actor, $company, $id);
            return isset($match[2]) ? $this->payrollDownload(
                $actor, $company, 'payslip', $id, 'payroll.payslip_exported', PayrollExports::payslip($payslip),
                ['view' => 'payroll'],
            ) : [200, $payslip];
        }
        if ($method === 'GET' && $resource === 'payroll/my-payslips') {
            return [200, ['payslips' => $this->payroll->myPayslips($actor, $company, Input::integer($_GET['after'] ?? 0, 'after', 0))]];
        }
        if ($method === 'GET' && preg_match('#^payroll/my-payslips/([0-9]{1,19})(\.csv)?$#D', $resource, $match)) {
            $id = Input::integer($match[1], 'payslip_id');
            $payslip = $this->payroll->myPayslip($actor, $company, $id);
            return isset($match[2]) ? $this->payrollDownload(
                $actor, $company, 'payslip', $id, 'payroll.payslip_exported', PayrollExports::payslip($payslip),
                ['view' => 'employee'],
            ) : [200, $payslip];
        }
        if (preg_match('#^payroll/my-payslips/([0-9]{1,19})/inquiries(\.csv)?$#D', $resource, $match)) {
            $payslip = Input::integer($match[1], 'payslip_id');
            if ($method === 'GET') {
                $inquiries = $this->payrollInquiries->forEmployee($actor, $company, $payslip, Input::integer($_GET['after'] ?? 0, 'after', 0));
                return isset($match[2]) ? $this->payrollDownload(
                    $actor, $company, 'payslip', $payslip, 'payroll.inquiries_exported',
                    PayrollExports::inquiries($inquiries, employeeView: true), ['view' => 'employee', 'row_count' => count($inquiries)],
                ) : [200, ['inquiries' => $inquiries]];
            }
            if ($method === 'POST' && !isset($match[2])) {
                return [201, $this->payrollInquiries->open($actor, $company, $payslip, $this->requestKey(), $input)];
            }
            throw new BusinessError(404, 'route_not_found');
        }
        if ($method === 'GET' && in_array($resource, ['payroll/inquiries', 'payroll/inquiries.csv'], true)) {
            $inquiries = $this->payrollInquiries->reviewQueue(
                $actor, $company, Input::integer($_GET['after'] ?? 0, 'after', 0), $_GET['state'] ?? null,
            );
            return str_ends_with($resource, '.csv') ? $this->payrollDownload(
                $actor, $company, 'company', $company, 'payroll.inquiries_exported', PayrollExports::inquiries($inquiries),
                ['view' => 'review_queue', 'row_count' => count($inquiries)],
            ) : [200, ['inquiries' => $inquiries]];
        }
        if ($method === 'GET' && preg_match('#^payroll/inquiries/([0-9]{1,19})$#D', $resource, $match)) {
            return [200, $this->payrollInquiries->reviewDetail($actor, $company, Input::integer($match[1], 'inquiry_id'))];
        }
        if ($method === 'POST' && preg_match('#^payroll/inquiries/([0-9]{1,19})/(answer|acknowledge)$#D', $resource, $match)) {
            $inquiry = Input::integer($match[1], 'inquiry_id');
            $key = $this->requestKey();
            return [200, $match[2] === 'answer'
                ? $this->payrollInquiries->answer($actor, $company, $inquiry, $key, $input)
                : $this->payrollInquiries->acknowledge($actor, $company, $inquiry, $key, $input)];
        }
        if (!preg_match('#^payroll/runs/([0-9]{1,19})(?:/(trial|submit|return|close|publish|verify-closure|adjustments|delegation-candidates|delegate|revoke-delegation|department-costs(?:\.csv)?))?$#D', $resource, $match)) {
            throw new BusinessError(404, 'route_not_found');
        }
        $id = Input::integer($match[1], 'payroll_run_id');
        return match ($method . '/' . ($match[2] ?? '')) {
            'POST/trial' => [200, $this->payroll->trial($actor, $company, $id, $this->requestKey(), $input)],
            'GET/adjustments' => [200, ['adjustments' => $this->payrollAdjustments->forRun(
                $actor, $company, $id, Input::integer($_GET['after'] ?? 0, 'after', 0),
            )]],
            'POST/adjustments' => [201, $this->payrollAdjustments->record($actor, $company, $id, $this->requestKey(), $input)],
            'GET/delegation-candidates' => [200, ['reviewers' => $this->payroll->delegationCandidates(
                $actor, $company, $id, Input::integer($_GET['after'] ?? 0, 'after', 0),
            )]],
            'POST/delegate', 'POST/revoke-delegation' => [200, $this->payroll->setDelegation(
                $actor, $company, $id, $this->requestKey(), $input, $match[2] === 'delegate',
            )],
            'POST/submit', 'POST/return', 'POST/close', 'POST/publish' => [200, $this->payroll->review(
                $actor, $company, $id, $match[2], $this->requestKey(), $input,
            )],
            'GET/verify-closure' => [200, $this->payroll->verifyClosure($actor, $company, $id)],
            'GET/department-costs' => [200, $this->payrollCosts->forRun($actor, $company, $id)],
            'GET/department-costs.csv' => $this->payrollDownload(
                $actor, $company, 'payroll_run', $id, 'payroll.costs_exported',
                PayrollExports::costs([$this->payrollCosts->forRun($actor, $company, $id)]), ['view' => 'run'],
            ),
            'GET/' => [200, $this->payroll->detail($actor, $company, $id, Input::integer($_GET['after'] ?? 0, 'after', 0))],
            default => throw new BusinessError(404, 'route_not_found'),
        };
    }

    private function payrollDownload(
        Access $actor,
        int $company,
        string $type,
        int $id,
        string $action,
        CsvDownload $download,
        array $facts,
    ): array {
        $this->operations->audit($actor, $company, $type, $id, $action, $facts);
        return [200, $download];
    }

    private function groupCostDownload(Access $actor, array $report): array
    {
        $download = PayrollExports::costs($report['companies'], $report['totals_by_currency']);
        $this->db->transaction(function () use ($actor, $report): void {
            foreach ($report['companies'] as $company) {
                $this->operations->audit($actor, $company['company_id'], 'payroll_run', $company['run_id'],
                    'payroll.costs_exported', ['view' => 'group', 'period_start' => $report['period_start']]);
            }
        });
        return [200, $download];
    }

    private function performanceRoute(string $method, string $resource, Access $actor, int $company, array $input): array
    {
        if ($resource === 'performance/cycles') {
            return match ($method) {
                'GET' => [200, ['cycles' => $this->performance->cycles($actor, $company, Input::integer($_GET['after'] ?? 0, 'after', 0))]],
                'POST' => [201, $this->performance->create($actor, $company, $this->requestKey(), $input)],
                default => throw new BusinessError(404, 'route_not_found'),
            };
        }
        if (preg_match('#^performance/cycles/([0-9]{1,19})(?:/(participants|advance))?$#D', $resource, $match)) {
            $cycle = Input::integer($match[1], 'cycle_id');
            return match ($method . '/' . ($match[2] ?? '')) {
                'GET/' => [200, $this->performance->detail($actor, $company, $cycle, Input::integer($_GET['after'] ?? 0, 'after', 0))],
                'POST/participants' => [201, $this->performance->enroll($actor, $company, $cycle, $this->requestKey(), $input)],
                'POST/advance' => [200, $this->performance->advance($actor, $company, $cycle, $this->requestKey(), $input)],
                default => throw new BusinessError(404, 'route_not_found'),
            };
        }
        if (!preg_match('#^performance/cycles/([0-9]{1,19})/participants/([0-9]{1,19})'
            . '(?:/(goals|confirm-goals|self-assessment|evaluation|calibration|amendment|department-costs))?$#D', $resource, $match)) {
            throw new BusinessError(404, 'route_not_found');
        }
        $cycle = Input::integer($match[1], 'cycle_id');
        $participant = Input::integer($match[2], 'participant_id');
        $action = $match[3] ?? '';
        return match ($method . '/' . $action) {
            'GET/' => [200, $this->performance->view($actor, $company, $cycle, $participant)],
            'GET/department-costs' => [200, $this->performance->departmentCosts(
                $actor, $company, $cycle, $participant, Input::date($_GET['period_start'] ?? null, 'period_start'),
            )],
            'POST/goals', 'POST/confirm-goals', 'POST/self-assessment' => [200, $this->performance->updateParticipant(
                $actor, $company, $cycle, $participant, $action, $this->requestKey(), $input,
            )],
            'POST/evaluation', 'POST/calibration', 'POST/amendment' => [201, $this->performance->recordRevision(
                $actor, $company, $cycle, $participant, $action === 'evaluation' ? 'manager' : $action, $this->requestKey(), $input,
            )],
            default => throw new BusinessError(404, 'route_not_found'),
        };
    }

    private function employeeRoute(string $method, string $resource, Access $actor, int $company, array $input): array
    {
        if ($method === 'GET' && $resource === 'employee/workbench') {
            return [200, [
                'requests' => $this->employeeServices->myRequests($actor, $company, 0, pendingOnly: true),
                'handover_tasks' => $this->offboarding->myPendingTasks($actor, $company),
            ]];
        }
        if ($method === 'GET' && $resource === 'employee/me') {
            return [200, $this->employeeServices->profile($actor, $company, $_GET['on'] ?? null)];
        }
        if ($method === 'GET' && $resource === 'employee/review-queue') {
            return [200, ['requests' => $this->employeeServices->reviewQueue(
                $actor, $company, Input::integer($_GET['after'] ?? 0, 'after', 0), $_GET['state'] ?? null,
            )]];
        }
        if ($resource === 'employee/requests') {
            return match ($method) {
                'GET' => [200, ['requests' => $this->employeeServices->myRequests($actor, $company, Input::integer($_GET['after'] ?? 0, 'after', 0))]],
                'POST' => [201, $this->employeeServices->submit($actor, $company, $this->requestKey(), $input)],
                default => throw new BusinessError(404, 'route_not_found'),
            };
        }
        if (!preg_match('#^employee/requests/([0-9]{1,19})(?:/(approve|reject|withdraw))?$#D', $resource, $match)) {
            throw new BusinessError(404, 'route_not_found');
        }
        $id = Input::integer($match[1], 'employee_request_id');
        return match ($method . '/' . ($match[2] ?? '')) {
            'GET/' => [200, $this->employeeServices->detail($actor, $company, $id)],
            'POST/approve', 'POST/reject', 'POST/withdraw' => [200, $this->employeeServices->decide(
                $actor, $company, $id, $match[2], $this->requestKey(), $input,
            )],
            default => throw new BusinessError(404, 'route_not_found'),
        };
    }

    private function offboardingRoute(string $method, string $resource, Access $actor, int $company, array $input): array
    {
        if ($resource === 'offboarding') {
            return match ($method) {
                'GET' => [200, ['cases' => $this->offboarding->cases($actor, $company, Input::integer($_GET['after'] ?? 0, 'after', 0))]],
                'POST' => [201, $this->offboarding->start($actor, $company, $this->requestKey(), $input)],
                default => throw new BusinessError(404, 'route_not_found'),
            };
        }
        if ($method === 'POST' && preg_match('#^offboarding/([0-9]{1,19})/tasks/([A-Za-z0-9._-]{1,48})/confirm$#D', $resource, $match)) {
            return [200, $this->offboarding->confirm($actor, $company, Input::integer($match[1], 'case_id'),
                Input::code($match[2], 'task_code'), $this->requestKey(), $input)];
        }
        if (!preg_match('#^offboarding/([0-9]{1,19})(?:/(complete|cancel))?$#D', $resource, $match)) {
            throw new BusinessError(404, 'route_not_found');
        }
        $case = Input::integer($match[1], 'case_id');
        return match ($method . '/' . ($match[2] ?? '')) {
            'GET/' => [200, $this->offboarding->detail($actor, $company, $case)],
            'POST/complete', 'POST/cancel' => [200, $this->offboarding->decide($actor, $company, $case, $match[2], $this->requestKey(), $input)],
            default => throw new BusinessError(404, 'route_not_found'),
        };
    }

    private function attendanceRoute(string $method, string $resource, Access $actor, int $company, array $input): array
    {
        if ($method === 'GET' && $resource === 'attendance/workforce') {
            return [200, ['workforce' => $this->workforce->attendanceDirectory(
                $actor, $company, Input::date($_GET['workday'] ?? null, 'workday'), Input::integer($_GET['after'] ?? 0, 'after', 0),
            )]];
        }
        if ($method === 'GET' && $resource === 'attendance/watermark') {
            return [200, ['watermark' => $this->attendance->watermark($actor, $company)]];
        }
        if ($method === 'GET' && $resource === 'attendance/imports') {
            return [200, ['batches' => $this->attendanceImports->batches(
                $actor, $company, Input::integer($_GET['after'] ?? 0, 'after', 0),
            )]];
        }
        if ($method === 'POST' && $resource === 'attendance/imports') {
            return [201, $this->attendanceImports->submit($actor, $company, $this->requestKey(), $input)];
        }
        if (preg_match('#^attendance/imports/([0-9]{1,19})(/run|/retry)?$#D', $resource, $match)) {
            $id = Input::integer($match[1], 'import_id');
            return match ($method . ($match[2] ?? '')) {
                'GET' => [200, $this->attendanceImports->status($actor, $company, $id)],
                'POST/run' => [200, $this->attendanceImports->run($actor, $company, $id, $input)],
                'POST/retry' => [200, $this->attendanceImports->retry($actor, $company, $id, $this->requestKey(), $input)],
                default => throw new BusinessError(404, 'route_not_found'),
            };
        }
        if (!preg_match('#^attendance/shifts/([0-9]{1,19})(?:/(punches|resolution))?$#D', $resource, $match)) {
            throw new BusinessError(404, 'route_not_found');
        }
        $shift = Input::integer($match[1], 'shift_id');
        return match ($method . '/' . ($match[2] ?? '')) {
            'GET/' => [200, $this->attendance->detail($actor, $company, $shift)],
            'POST/punches' => [200, $this->attendance->punch($actor, $company, $shift, $this->requestKey(), $input)],
            'POST/resolution' => [200, $this->attendance->reconcile($actor, $company, $shift, $this->requestKey(), $input)],
            default => throw new BusinessError(404, 'route_not_found'),
        };
    }

    private function workforceRoute(
        string $method,
        string $resource,
        Access $actor,
        int $company,
        int $employment,
        array $input,
    ): array {
        if ($method === 'GET' && $resource === 'shifts') {
            if (isset($_GET['month'])) {
                if (isset($_GET['workday'])) {
                    throw new BusinessError(422, 'invalid_field', ['field' => 'workday']);
                }
                return [200, $this->attendance->monthlyRoster($actor, $company, $employment, $_GET['month'])];
            }
            return [200, ['shifts' => $this->attendance->roster(
                $actor, $company, $employment, Input::date($_GET['workday'] ?? null, 'workday'),
            )]];
        }
        if ($method === 'GET' && $resource === 'leave') {
            return [200, $this->leave->summary($actor, $company, $employment, Input::date($_GET['workday'] ?? null, 'workday'))];
        }
        if ($method === 'GET' && $resource === 'attendance-certifications') {
            return [200, ['certifications' => $this->attendanceCertifications->history(
                $actor, $company, $employment, Input::integer($_GET['after'] ?? 0, 'after', 0),
            )]];
        }
        if (preg_match('#^leave/([0-9]{1,19})(?:/(approve|deny|cancel))?$#D', $resource, $match)) {
            $leaveId = Input::integer($match[1], 'leave_id');
            if ($method === 'GET' && !isset($match[2])) {
                return [200, $this->leave->detail($actor, $company, $employment, $leaveId)];
            }
            if ($method === 'POST' && isset($match[2])) {
                return [200, $this->leave->decide($actor, $company, $employment, $leaveId, $match[2], $this->requestKey(), $input)];
            }
        }
        if ($method !== 'POST') {
            throw new BusinessError(404, 'route_not_found');
        }
        $key = $this->requestKey();
        return match ($resource) {
            'account' => [200, $this->workforce->linkAccount(
                $actor, $company, $employment, $key, Input::integer($input['account_id'] ?? null, 'account_id'),
            )],
            'manager' => [200, $this->workforce->assignManager($actor, $company, $employment, $key, $input)],
            'shifts' => [201, $this->attendance->schedule($actor, $company, $employment, $key, $input)],
            'attendance-certifications' => [201, $this->attendanceCertifications->certify($actor, $company, $employment, $key, $input)],
            'leave' => [201, $this->leave->request($actor, $company, $employment, $key, $input)],
            'leave/grants' => [200, $this->leave->grant($actor, $company, $employment, $key, $input)],
            default => throw new BusinessError(404, 'route_not_found'),
        };
    }

    private function position(string $method, string $resource, Access $actor, int $company, int $position, array $input): array
    {
        if ($method === 'GET' && $resource === 'revisions') {
            return [200, ['revisions' => $this->organization->history($actor, $company, $position)]];
        }
        if ($method === 'GET' && $resource === 'headcount') {
            return [200, $this->organization->headcount($actor, $company, $position, Input::date($_GET['on'] ?? null, 'on'))];
        }
        if ($method === 'GET' && $resource === 'requisitions') {
            return [200, ['requisitions' => $this->recruitment->requisitions(
                $actor, $company, $position, Input::integer($_GET['after'] ?? 0, 'after', 0),
            )]];
        }
        if ($method === 'GET' && preg_match('#^requisitions/([0-9]{1,19})$#D', $resource, $match)) {
            return [200, $this->recruitment->requisitionApplications(
                $actor, $company, $position, Input::integer($match[1], 'requisition_id'),
                Input::integer($_GET['after'] ?? 0, 'after', 0),
            )];
        }
        if ($method === 'GET' && preg_match('#^applications/([0-9]{1,19})$#D', $resource, $match)) {
            return [200, $this->recruitment->dossier($actor, $company, $position, Input::integer($match[1], 'application_id'))];
        }
        if ($method !== 'POST') {
            throw new BusinessError(404, 'route_not_found');
        }
        if ($resource === 'recruiters') {
            return [200, $this->organization->grantRecruitingPosition(
                $actor, $company, $position, Input::integer($input['account_id'] ?? null, 'account_id'),
            )];
        }

        $key = $this->requestKey();
        $result = match ($resource) {
            'revisions' => $this->organization->revisePosition($actor, $company, $position, $key, $input),
            'budgets' => $this->organization->budget($actor, $company, $position, $key, $input),
            'requisitions' => $this->recruitment->request($actor, $company, $position, $key, $input),
            default => $this->workflow($resource, $actor, $company, $position, $key, $input),
        };
        return [200, $result];
    }

    private function workflow(string $resource, Access $actor, int $company, int $position, string $key, array $input): array
    {
        if (!preg_match('#^(requisitions|applications|offers)/([0-9]{1,19})/([a-z]+)$#D', $resource, $match)) {
            throw new BusinessError(404, 'route_not_found');
        }
        $id = Input::integer($match[2], 'id');
        return match ($match[1] . '/' . $match[3]) {
            'requisitions/open' => $this->recruitment->open(
                $actor, $company, $position, $id, $key, Input::integer($input['version'] ?? null, 'version'),
                isset($input['approval_id']) || isset($input['approval_revision']) ? Input::integer($input['approval_id'] ?? null, 'approval_id') : null,
                isset($input['approval_id']) || isset($input['approval_revision']) ? Input::integer($input['approval_revision'] ?? null, 'approval_revision') : null,
            ),
            'requisitions/apply' => $this->recruitment->apply($actor, $company, $position, $id, $key, $input),
            'applications/interview' => $this->recruitment->interview($actor, $company, $position, $id, $key, $input),
            'applications/schedule' => $this->recruitment->scheduleInterview($actor, $company, $position, $id, $key, $input),
            'applications/offer' => $this->recruitment->draft($actor, $company, $position, $id, $key, $input),
            'offers/sign', 'offers/accept', 'offers/revoke' => $this->recruitment->decide(
                $actor, $company, $position, $id, $match[3], $key, $input,
            ),
            'offers/onboard' => $this->employment->onboard($actor, $company, $position, $id, $key, $input),
            default => throw new BusinessError(404, 'route_not_found'),
        };
    }

    private function onboardingRoute(string $method, string $resource, Access $actor, int $company, array $input): array
    {
        if ($method === 'GET') {
            $after = Input::integer($_GET['after'] ?? 0, 'after', 0);
            if (preg_match('#^(approvals|plans)/([0-9]{1,19})$#D', $resource, $match)) {
                $id = Input::integer($match[2], 'id');
                return [200, $match[1] === 'approvals'
                    ? $this->onboarding->funding()->ledger($actor, $company, $id)
                    : $this->onboarding->plan($actor, $company, $id)];
            }
            return [200, [$resource => match ($resource) {
                'approvals' => $this->onboarding->funding()->approved($actor, $company, $after),
                'templates' => $this->onboarding->templates($actor, $company, $after),
                'offers' => $this->onboarding->offers($actor, $company, $after),
                'plans' => $this->onboarding->plans($actor, $company, $after),
                'tasks' => $this->onboarding->tasks($actor, $company, $after),
                default => throw new BusinessError(404, 'route_not_found'),
            }]];
        }
        if ($method !== 'POST') {
            throw new BusinessError(404, 'route_not_found');
        }
        $key = $this->requestKey();
        if (preg_match('#^approvals/([0-9]{1,19})/requisitions$#D', $resource, $match)) {
            return [201, $this->onboarding->publishRequisition($actor, $company, Input::integer($match[1], 'approval_id'), $key, $input)];
        }
        if (preg_match('#^plans/([0-9]{1,19})/(activate|documents|reschedule|cancel|identity|support)$#D', $resource, $match)) {
            $id = Input::integer($match[1], 'plan_id');
            return [200, $match[2] === 'activate'
                ? $this->onboarding->activate($actor, $company, $id)
                : $this->onboarding->change($actor, $company, $id, $match[2], $key, $input)];
        }
        if (preg_match('#^tasks/([0-9]{1,19})/complete$#D', $resource, $match)) {
            return [200, $this->onboarding->finishTask($actor, $company, Input::integer($match[1], 'task_id'), $key, $input)];
        }
        return match ($resource) {
            'templates' => [201, $this->onboarding->template($actor, $company, $key, $input)],
            'plans' => [201, $this->onboarding->create($actor, $company, $key, $input)],
            'due' => [200, $this->onboarding->due($actor, $company, Input::integer($input['after'] ?? 0, 'after', 0))],
            default => throw new BusinessError(404, 'route_not_found'),
        };
    }

    private function startSession(): void
    {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('people_session');
        session_set_cookie_params([
            'lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => getenv('HCM_COOKIE_SECURE') !== '0',
        ]);
        if (!session_start()) {
            throw new BusinessError(503, 'session_unavailable');
        }
    }

    private function hasSession(): bool
    {
        return isset($_SESSION['group_id'], $_SESSION['account_id']) && ($_SESSION['expires_at'] ?? 0) > time();
    }

    private function body(): array
    {
        $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
        if ($type !== 'application/json') {
            throw new BusinessError(415, 'json_required');
        }
        $raw = file_get_contents('php://input', false, null, 0, 65537);
        if ($raw === false || strlen($raw) > 65536) {
            throw new BusinessError(413, 'request_too_large');
        }
        $value = json_decode($raw, true, 32);
        if (!is_array($value) || !str_starts_with(ltrim($raw), '{')) {
            throw new BusinessError(400, 'invalid_json_object');
        }
        return $value;
    }

    private function talent(Access $actor,int $company,string $method,string $path,array $input): array
    {
        $skills=new TalentSkills($this->db,$this->operations);
        $market=new InternalMarket($this->db,$this->operations);
        $after=Input::integer($_GET['after'] ?? 0,'after',0);
        $moves=new InternalMoves($this->db,$this->operations);
        if ($method==='GET' && $path==='moves') return [200,$moves->board($actor,$company,$after)];
        if ($method==='GET' && $path==='offers') return [200,$moves->offers($actor,$company,$after)];
        if ($method==='GET' && preg_match('#^offers/([0-9]+)$#D',$path,$m)) return [200,$moves->preview($actor,$company,Input::integer($m[1],'application_id'),Input::date($_GET['effective_date'] ?? null,'effective_date'))];
        if ($method==='GET' && preg_match('#^moves/([0-9]+)$#D',$path,$m)) return [200,$moves->detail($actor,$company,Input::integer($m[1],'move_id'))];
        if ($method==='POST' && $path==='moves') return [201,$moves->reserve($actor,$company,$this->requestKey(),$input)];
        if ($method==='POST' && preg_match('#^moves/([0-9]+)/(source-sign|target-sign|contract|withdraw|release-blocked|handover-complete|apply)$#D',$path,$m)) {
            $id=Input::integer($m[1],'move_id');
            if ($m[2]==='apply') {
                $actor->company($company,'hr');
                return [200,$this->operations->once($actor,$company,'move.apply',$this->requestKey(),['move_id'=>$id],
                    fn()=>$this->employment->applyReservedMove($actor,$company,$id))];
            }
            return [200,$moves->update($actor,$company,$id,$this->requestKey(),$m[2],$input)];
        }
        if ($method==='GET') {
            if (in_array($path,['skills/mine','skills/review'],true)) {
                return [200,$skills->inbox($actor,$company,substr($path,7),$after,$path==='skills/mine'?($_GET['state'] ?? null):null)];
            }
            if ($path==='skills/search') return [200,$skills->search($actor,$company,Input::code($_GET['skill'] ?? null,'skill'),$after)];
            if (in_array($path,['market','panel'],true)) return [200,$market->listing($actor,$company,$path,$after)];
            if ($path==='applications') return [200,$market->mine($actor,$company,$after)];
            if (preg_match('#^(market|panel)/([0-9]+)$#D',$path,$m)) {
                $id=Input::integer($m[2],'opening_id');
                return [200,$m[1]==='market'?$market->preview($actor,$company,$id):$market->candidates($actor,$company,$id,$after)];
            }
        }
        if ($method==='POST') {
            $key=$this->requestKey();
            if ($path==='skills') return [201,$skills->add($actor,$company,$key,$input)];
            if ($path==='openings') return [201,$market->post($actor,$company,$key,$input)];
            if (preg_match('#^skills/([0-9]+)/(visibility|review)$#D',$path,$m)) {
                return [200,$skills->change($actor,$company,Input::integer($m[1],'evidence_id'),$m[2],$key,$input)];
            }
            if (preg_match('#^market/([0-9]+)/apply$#D',$path,$m)) return [201,$market->apply($actor,$company,Input::integer($m[1],'opening_id'),$key,$input)];
            if (preg_match('#^applications/([0-9]+)/score$#D',$path,$m)) return [200,$market->score($actor,$company,Input::integer($m[1],'application_id'),$key,$input)];
            if (preg_match('#^applications/([0-9]+)/withdraw$#D',$path,$m)) return [200,$market->withdraw($actor,$company,Input::integer($m[1],'application_id'),$key,$input)];
        }
        throw new BusinessError(404,'route_not_found');
    }

    private function requestKey(): string
    {
        return Input::code($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null, 'request_key');
    }
}
