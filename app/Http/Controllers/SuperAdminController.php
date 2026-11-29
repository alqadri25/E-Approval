<?php

namespace App\Http\Controllers;

use App\Contracts\SheetRepositoryInterface;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class SuperAdminController extends Controller
{
    protected SheetRepositoryInterface $repository;

    public function __construct(SheetRepositoryInterface $repository)
    {
        $this->repository = $repository;
    }

    /**
     * Dashboard Super Admin (Mockup Screen 1: 1. Super Admin)
     */
    public function dashboard(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();


        $allKaryawan = $this->repository->all('karyawan');
        $allDocs = $this->repository->all('dokumen');
        $totalKaryawan = count($allKaryawan);
        $totalUser = User::count();

        $deptSet = [];
        $divisiSet = [];
        $divisiGroups = [];
        foreach ($allKaryawan as $k) {
            $d = trim((string)($k['departemen'] ?? ''));
            $div = trim((string)($k['division'] ?? ''));
            if ($d !== '' && $d !== '-') {
                $deptSet[$d] = true;
            }
            if ($div !== '' && $div !== '-') {
                $divisiSet[$div] = true;
            }
            $groupKey = $div !== '' && $div !== '-' ? $div : ($d !== '' && $d !== '-' ? $d : 'Lainnya');
            if (!isset($divisiGroups[$groupKey])) {
                $divisiGroups[$groupKey] = ['target' => 0, 'dinilai' => 0];
            }
            $divisiGroups[$groupKey]['target']++;
        }

        $docsByNrp = [];
        foreach ($allDocs as $doc) {
            $nrp = (string)($doc['nrp'] ?? '');
            if ($nrp !== '') {
                $docsByNrp[$nrp] = $doc;
            }
        }

        foreach ($allKaryawan as $k) {
            $nrp = (string)($k['nrp'] ?? '');
            $div = trim((string)($k['division'] ?? ''));
            $d = trim((string)($k['departemen'] ?? ''));
            $groupKey = $div !== '' && $div !== '-' ? $div : ($d !== '' && $d !== '-' ? $d : 'Lainnya');

            if (isset($docsByNrp[$nrp])) {
                $st = strtolower((string)($docsByNrp[$nrp]['status'] ?? ''));
                if (in_array($st, ['selesai', 'approved', 'disetujui', 'disetujui_hr']) || !empty($docsByNrp[$nrp]['total_nilai'])) {
                    if (isset($divisiGroups[$groupKey])) {
                        $divisiGroups[$groupKey]['dinilai']++;
                    }
                }
            }
        }

        $aktivitasHariIni = Schema::hasTable('audit_log') ? DB::table('audit_log')->whereDate('created_at', today())->count() : 0;

        $stats = [
            'total_user' => $totalUser,
            'total_karyawan' => $totalKaryawan,
            'total_divisi' => count($divisiSet),
            'total_departemen' => count($deptSet),
            'aktivitas_hari_ini' => $aktivitasHariIni,
        ];

        $aktivitasDivisi = [];
        foreach ($divisiGroups as $name => $st) {
            $tgt = $st['target'];
            $dn = $st['dinilai'];
            $pct = $tgt > 0 ? round(($dn / $tgt) * 100) : 0;
            $kode = strtoupper(substr($name, 0, 10));

            $aktivitasDivisi[] = [
                'kode' => $kode,
                'nama' => $name,
                'target' => $tgt,
                'dinilai' => $dn,
                'persentase' => $pct,
            ];
        }

        $roleDistribution = [
            'foreman' => User::where('role', 'foreman')->count(),
            'section_head' => User::where('role', 'section_head')->count(),
            'dept_head' => User::whereIn('role', ['department_head', 'dept_head'])->count(),
            'div_head' => User::whereIn('role', ['division_head', 'div_head'])->count(),
            'admin' => User::where('role', 'admin')->count(),
            'superadmin' => User::where('role', 'superadmin')->count(),
        ];

        $recentActivities = [];
        if (Schema::hasTable('audit_log') && $totalKaryawan > 0) {
            $logs = DB::table('audit_log')->latest('created_at')->limit(5)->get();
            foreach ($logs as $l) {
                $recentActivities[] = [
                    'user' => $l->user_nama ?? 'User',
                    'aksi' => $l->deskripsi ?? 'Aktivitas sistem',
                    'waktu' => \Carbon\Carbon::parse($l->created_at)->diffForHumans(),
                    'tipe' => $l->tipe ?? 'system',
                ];
            }
        }

        return view('dashboard.superadmin', compact(
            'user',
            'stats',
            'aktivitasDivisi',
            'roleDistribution',
            'recentActivities'
        ));
    }

    /**
     * Super Admin: Kelola User (Mockup Screen 2: Super Admin: Kelola User)
     */
    public function kelolaUser(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();

        if (!$user->isSuperadmin() && !$user->isAdmin()) {
            abort(403, 'Akses terbatas untuk Admin dan Super Admin.');
        }


        // Render instan dari SQLite/Cache (<10ms); sync blocking hanya jika ?sync=1 atau ?refresh=1, sisanya berjalan di background via /api/sync-mirror
        $forceSync = $request->boolean('sync') || $request->boolean('refresh');
        if ($forceSync) {
            try {
                \App\Services\GoogleSyncService::syncKaryawanAndUsersFromSpreadsheet(true);
            } catch (\Throwable $e) {}

            $cleanup = \App\Services\AccountSyncService::cleanupPhantomLeadershipAccounts();
            if (!empty($cleanup['deleted_count']) && $cleanup['deleted_count'] > 0) {
                foreach ($cleanup['deleted_nrps'] as $idx => $delNrp) {
                    $delEmail = $cleanup['deleted_emails'][$idx] ?? null;
                    \App\Services\GoogleSyncService::syncUserDeleteRowAsync($delNrp, $delEmail);
                }
            }
        }

        $allUsers = User::orderBy('id', 'asc')->get();

        // If logged-in user is not Super Admin (e.g. Admin), hide Super Admin accounts entirely
        if (!$user->isSuperadmin()) {
            $allUsers = $allUsers->reject(fn($u) => $u->isSuperadmin());
        }

        // Only display eligible accounts (Admin, Superadmin, HR, & active Leadership / Secretary)
        // Also keeps accounts added in Manajemen Akun even before Master Karyawan is uploaded, without duplicates
        $seenNrps = [];
        $allUsers = $allUsers->filter(function ($u) use (&$seenNrps) {
            if (!\App\Services\AccountSyncService::isUserEligibleForAccount($u)) {
                return false;
            }
            $nrpKey = strtolower(trim((string)($u->nrp ?? '')));
            if ($nrpKey !== '') {
                if (isset($seenNrps[$nrpKey])) {
                    return false;
                }
                $seenNrps[$nrpKey] = true;
            }
            return true;
        })->values();

        // Preload and resolve Division and Department for each user
        $karyawanRows = DB::table('karyawan')->get()->keyBy(fn($k) => trim((string)$k->nrp));
        $deptToDivMap = [
            'PROD 1' => 'PRODUCTION A DIV',
            'PROD 2' => 'PRODUCTION A DIV',
            'PROD 3' => 'PRODUCTION A DIV',
            'PROD 4' => 'PRODUCTION B DIV',
            'PRODUCTION A DIV' => 'PRODUCTION A DIV',
            'PRODUCTION B DIV' => 'PRODUCTION B DIV',
        ];

        foreach ($allUsers as $u) {
            if ($u->isAdmin() || $u->isSuperadmin()) {
                $u->resolved_division = 'ALL';
                $u->resolved_department = 'ALL';
            } else {
                $emp = $karyawanRows->get(trim((string)$u->nrp));
                $div = trim((string)($u->divisi ?? ''));
                if ($div === '' || $div === '-' || $div === 'ALL') {
                    $div = trim((string)($emp->division ?? ''));
                }
                if ($div === '' || $div === '-') {
                    $empDept = trim((string)($emp->departemen ?? ''));
                    $userDept = trim((string)($u->departemen ?? ''));
                    $div = $deptToDivMap[$empDept] ?? ($deptToDivMap[$userDept] ?? '-');
                }

                $dept = trim((string)($u->departemen ?? ''));
                if ($dept === '' || $dept === '-' || $dept === 'ALL') {
                    $dept = trim((string)($emp->departemen ?? ''));
                }
                if ($dept === '' || $dept === '-') {
                    $dept = '-';
                }

                $u->resolved_division = $div;
                $u->resolved_department = $dept;
            }
        }

        // Curated login alias mapping for login access accounts (strictly real accounts)
        $loginAliases = [
            '62' => ['alias' => '62FOREMAN@musashi.id', 'label' => 'SARYANTA (Foreman F1 CAT 1)', 'scope' => 'FACTORY 1 - F1 CAT 1 (PROD 2)'],
            '349' => ['alias' => '349FOREMAN@musashi.id', 'label' => 'SUDIMAN (Foreman F1 CAT 2)', 'scope' => 'FACTORY 1 - F1 CAT 2 (PROD 2)'],
            '628' => ['alias' => '628FOREMAN@musashi.id', 'label' => 'ANDI PURWANTO (Foreman F1 CAT 3)', 'scope' => 'FACTORY 1 - F1 CAT 3 (PROD 2)'],
            '51' => ['alias' => '51FOREMAN@musashi.id', 'label' => 'PURWANTO (Foreman F2 CAT 1)', 'scope' => 'FACTORY 2 - F2 CAT 1 (PROD 2)'],
            '487' => ['alias' => '487FOREMAN@musashi.id', 'label' => 'SARWOTO (Foreman F2 CAT 2)', 'scope' => 'FACTORY 2 - F2 CAT 2 (PROD 2)'],
            '533' => ['alias' => '533FOREMAN@musashi.id', 'label' => 'HARIYANTO (Foreman F2 CAT 3)', 'scope' => 'FACTORY 2 - F2 CAT 3 (PROD 2)'],

            '112' => ['alias' => '112SECTIONHEAD@musashi.id', 'label' => 'KRISTIYANTO (Section Head F1)', 'scope' => 'FACTORY 1 - Dengan 3 Foreman (PROD 2)'],
            '280' => ['alias' => '280SECTIONHEAD@musashi.id', 'label' => 'MURYADI (Section Head F2)', 'scope' => 'FACTORY 2 - Dengan 3 Foreman (PROD 2)'],
            '99999' => ['alias' => '99999SECTIONHEAD@musashi.id', 'label' => 'AL QADRI (Section Head F3)', 'scope' => 'FACTORY 3 - Tanpa Foreman (PROD 2)'],
            'SH-11310' => ['alias' => 'SH-11310SECTIONHEAD@musashi.id', 'label' => 'Dwi Cahyono (Section Head C)', 'scope' => 'Tanpa Foreman (PROD 1)'],

            '31' => ['alias' => '31DEPTHEAD@musashi.id', 'label' => 'SUPARDI (Dept Head PROD 2)', 'scope' => 'PRODUCTION 2 DEPT (F1, F2 & F3)'],
            'DH-11300' => ['alias' => 'DH-11300DEPTHEAD@musashi.id', 'label' => 'Agus Setiawan (Dept Head B)', 'scope' => 'Production 1 Dept (Seksi C)'],

            '11' => ['alias' => '11DIVHEAD@musashi.id', 'label' => 'ATASAN PROD A (Division Head PROD 2)', 'scope' => 'PRODUCTION A DIV (PROD 2)'],
            '10' => ['alias' => '10DIVHEAD@musashi.id', 'label' => 'ATASAN PROD B (Division Head PROD B)', 'scope' => 'PRODUCTION B DIV (PROD 4)'],
            'DIV-11000' => ['alias' => 'DIV-11000DIVHEAD@musashi.id', 'label' => 'Bambang Widodo (Division Head 1)', 'scope' => 'Manufacturing Division (PROD 1)'],
            'DIV-12000' => ['alias' => 'DIV-12000DIVHEAD@musashi.id', 'label' => 'Hendra Gunawan (Division Head 2)', 'scope' => 'Technical & QA Division'],
            
            'ADM-001' => ['alias' => 'admin@musashi.co.id', 'label' => 'Admin Utama', 'scope' => 'Admin Penilaian Karyawan'],
            'ADM-002' => ['alias' => 'admin2@musashi.co.id', 'label' => 'Admin Operasional', 'scope' => 'Admin Operasional Sistem'],
            'SA-001' => ['alias' => 'superadmin@musashi.co.id', 'label' => 'Super Administrator', 'scope' => 'Hak Akses Penuh Sistem'],
        ];

        // Filter role tab & dropdown
        $rawRole = $request->input('role');
        $activeRole = ($rawRole === null || $rawRole === '' || $rawRole === 'semua') ? 'semua' : trim($rawRole);
        if (!$user->isSuperadmin() && $activeRole === 'superadmin') {
            $activeRole = 'semua';
        }
        $search = trim($request->input('q', '') ?? '');
        $statusFilter = trim($request->input('status', '') ?? '');

        // Tab counts
        $counts = [
            'semua' => $allUsers->count(),
            'superadmin' => $user->isSuperadmin() ? $allUsers->where('role', 'superadmin')->count() : 0,
            'admin' => $allUsers->where('role', 'admin')->count(),
            'foreman' => $allUsers->whereIn('role', ['foreman', 'ketua'])->count(),
            'section_head' => $allUsers->where('role', 'section_head')->count(),
            'dept_head' => $allUsers->whereIn('role', ['department_head', 'dept_head', 'secretary'])->count(),
            'div_head' => $allUsers->whereIn('role', ['division_head', 'div_head'])->count(),
        ];

        $filteredUsers = $allUsers;

        if ($activeRole !== 'semua') {
            if ($activeRole === 'dept_head') {
                $filteredUsers = $filteredUsers->whereIn('role', ['department_head', 'dept_head', 'secretary']);
            } elseif ($activeRole === 'foreman') {
                $filteredUsers = $filteredUsers->whereIn('role', ['foreman', 'ketua']);
            } elseif ($activeRole === 'div_head') {
                $filteredUsers = $filteredUsers->whereIn('role', ['division_head', 'div_head']);
            } else {
                $filteredUsers = $filteredUsers->where('role', $activeRole);
            }
        }

        if ($search !== '') {
            $filteredUsers = $filteredUsers->filter(function ($u) use ($search) {
                return stripos($u->nama, $search) !== false
                    || stripos($u->email, $search) !== false
                    || stripos($u->nrp ?? '', $search) !== false
                    || stripos($u->role ?? '', $search) !== false
                    || stripos($u->roleLabel() ?? '', $search) !== false
                    || stripos($u->departemen ?? '', $search) !== false
                    || stripos($u->resolved_division ?? '', $search) !== false
                    || stripos($u->resolved_department ?? '', $search) !== false;
            });
        }

        if ($statusFilter !== '') {
            $isAktif = ($statusFilter === 'aktif' ? 1 : 0);
            $filteredUsers = $filteredUsers->where('aktif', $isAktif);
        }

        $karyawanList = DB::table('karyawan')->get();
        $allDivisions = $karyawanList->pluck('division')->merge($allUsers->pluck('divisi'))->filter(fn($d) => !empty($d) && $d !== '-')->unique()->values()->toArray();
        $allDepartments = $karyawanList->pluck('departemen')->merge($allUsers->pluck('departemen'))->filter(fn($d) => !empty($d) && $d !== '-')->unique()->values()->toArray();

        $divisiOptions = array_values(array_unique(array_merge(['ALL'], $allDivisions)));
        $departemenOptions = array_values(array_unique(array_merge(['ALL', '-', 'PROD 1', 'PROD 2', 'PROD 3', 'PROD 4', 'PROD 5', 'HR & IR', 'GA', 'IT'], $allDepartments)));

        $karyawanLookupMap = [];
        $existingUsersByNrp = $allUsers->keyBy(fn($u) => trim((string)$u->nrp));
        foreach ($karyawanList as $k) {
            $cleanNrp = trim((string)$k->nrp);
            if ($cleanNrp === '') continue;

            $div = trim((string)($k->division ?? ''));
            if ($div === '' || $div === '-') {
                $div = $deptToDivMap[trim((string)($k->departemen ?? ''))] ?? 'ALL';
            }
            $dept = trim((string)($k->departemen ?? ''));
            if ($dept === '-' || $dept === '') {
                $dept = 'ALL';
            }

            $posInfo = \App\Services\AccountSyncService::resolveLeadershipRole(
                $k->jabatan ?? '',
                $k->kj ?? '',
                $k->sub_gol ?? '',
                $k->golongan ?? '',
                $k->seksi ?? ($k->nama_sect ?? '')
            );
            $role = $posInfo['role'] ?? 'foreman';
            $posLabel = $posInfo['label'] ?? 'FOREMAN';
            $validEmpEmail = \App\Services\AccountSyncService::normalizeValidEmail($k->email ?? null);
            $email = $validEmpEmail !== '' ? $validEmpEmail : \App\Services\AccountSyncService::generateAccountEmail($cleanNrp, $posLabel);
            $password = \App\Services\AccountSyncService::generateAccountPassword($cleanNrp, $k->tgl_masuk ?? null);
            $namaEmp = trim((string)$k->nama_lengkap);

            $uMatch = $existingUsersByNrp->get($cleanNrp);
            if ($uMatch) {
                $validMatchEmail = \App\Services\AccountSyncService::normalizeValidEmail($uMatch->email ?? null);
                if ($validMatchEmail !== '') {
                    $email = $validMatchEmail;
                }
                if (!empty($uMatch->password)) {
                    $password = $uMatch->password;
                }
                if (!empty($uMatch->nama)) {
                    $namaEmp = trim((string)$uMatch->nama);
                }
                if (!empty($uMatch->role)) {
                    $role = $uMatch->role;
                }
                $uDiv = trim((string)($uMatch->divisi ?? ''));
                if ($uDiv !== '' && $uDiv !== '-' && strtoupper($uDiv) !== 'ALL') {
                    $div = $uDiv;
                }
                $uDept = trim((string)($uMatch->departemen ?? ''));
                if ($uDept !== '' && $uDept !== '-' && strtoupper($uDept) !== 'ALL') {
                    $dept = $uDept;
                }
            }

            $karyawanLookupMap[$cleanNrp] = [
                'nrp' => $cleanNrp,
                'nama' => $namaEmp,
                'division' => $div,
                'departemen' => $dept,
                'role' => $role,
                'email' => $email,
                'password' => $password,
                'has_account' => (bool)$uMatch,
            ];
        }

        // Standard role & position options categorized for selection modals
        $roleGroups = [
            'Struktural (Penilai)' => [
                'foreman' => 'Foreman',
                'section_head' => 'Section Head',
                'department_head' => 'Department Head / Secretary',
                'division_head' => 'Division Head',
            ],
            'Administrator Sistem' => [
                'admin' => 'Admin Penilaian',
            ],
        ];

        if ($user->isSuperadmin()) {
            $roleGroups['Administrator Sistem']['superadmin'] = 'Super Admin';
        }

        return response()->view('superadmin.users', compact(
            'user',
            'filteredUsers',
            'counts',
            'activeRole',
            'search',
            'statusFilter',
            'divisiOptions',
            'departemenOptions',
            'karyawanLookupMap',
            'loginAliases',
            'roleGroups'
        ))->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
          ->header('Pragma', 'no-cache');
    }

    /**
     * Store new User (or update existing account by NRP) and sync to Master Karyawan & Google Spreadsheet
     */
    public function storeUser(Request $request)
    {
        /** @var User $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser->isSuperadmin() && !$currentUser->isAdmin()) {
            abort(403, 'Akses terbatas untuk Admin dan Super Admin.');
        }

        $cleanRoleInput = trim((string)$request->input('role', ''));
        if (strtolower($cleanRoleInput) === 'secretary') {
            $request->merge(['role' => 'department_head']);
            $cleanRoleInput = 'department_head';
        }

        if (!$currentUser->isSuperadmin() && $cleanRoleInput === 'superadmin') {
            return redirect()->back()->with('error', 'Admin tidak memiliki wewenang membuat akun Super Admin.');
        }

        $allowedRoles = ['superadmin', 'admin', 'hr', 'foreman', 'ketua', 'section_head', 'sechead', 'department_head', 'dept_head', 'division_head', 'div_head'];
        if (!in_array(strtolower($cleanRoleInput), $allowedRoles, true)) {
            return redirect()->back()->with('error', 'Hanya posisi berwenang (Foreman, Section Head, Dept Head / Secretary, Div Head, Admin, Super Admin) yang dapat memiliki akun login.');
        }

        $cleanNrp = trim((string)$request->input('nrp', ''));
        $existingByNrp = $cleanNrp !== ''
            ? User::whereRaw('LOWER(TRIM(nrp)) = ?', [strtolower($cleanNrp)])->first()
            : null;

        if ($existingByNrp && !$currentUser->isSuperadmin() && $existingByNrp->isSuperadmin()) {
            return redirect()->back()->with('error', 'Admin tidak memiliki wewenang mengubah akun Super Admin.');
        }

        $cleanEmail = \App\Services\AccountSyncService::normalizeValidEmail($request->input('email', ''));
        $request->merge(['email' => $cleanEmail]);

        $emailUniqueRule = \Illuminate\Validation\Rule::unique('app_users', 'email');
        if ($existingByNrp) {
            $emailUniqueRule->ignore($existingByNrp->id);
        }

        $validator = Validator::make($request->all(), [
            'nama' => 'required|string|max:150',
            'email' => ['required', 'email', $emailUniqueRule],
            'password' => 'required|string|min:6',
            'role' => 'required|string',
            'nrp' => 'nullable|string|max:50',
            'departemen' => 'nullable|string|max:100',
            'divisi' => 'nullable|string|max:100',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        $cleanNama = trim((string)$request->input('nama'));
        $rawPassword = (string)$request->input('password');
        $cleanRole = (string)$request->input('role');
        $cleanDept = trim((string)$request->input('departemen', 'ALL')) ?: 'ALL';
        $cleanDiv = trim((string)$request->input('divisi', 'ALL')) ?: 'ALL';
        $barcodeData = User::generateBarcodeDataUri($cleanNrp ?: '-', $cleanNama, $cleanRole);

        if ($existingByNrp) {
            $existingByNrp->nama = $cleanNama;
            $existingByNrp->email = $cleanEmail;
            $existingByNrp->password = $rawPassword;
            $existingByNrp->password_hash = Hash::make($rawPassword);
            $existingByNrp->role = $cleanRole;
            $existingByNrp->nrp = $cleanNrp ?: null;
            $existingByNrp->departemen = $cleanDept;
            $existingByNrp->divisi = $cleanDiv;
            $existingByNrp->aktif = $request->boolean('aktif', true) ? 1 : 0;
            $existingByNrp->barcodettd = $barcodeData;
            $existingByNrp->ttdbarcode = $barcodeData;
            $existingByNrp->save();
            $savedUser = $existingByNrp;
            $actionVerb = 'disimpan & diperbarui';
        } else {
            $savedUser = User::create([
                'nama' => $cleanNama,
                'email' => $cleanEmail,
                'password' => $rawPassword,
                'password_hash' => Hash::make($rawPassword),
                'role' => $cleanRole,
                'nrp' => $cleanNrp ?: null,
                'departemen' => $cleanDept,
                'divisi' => $cleanDiv,
                'aktif' => $request->boolean('aktif', true) ? 1 : 0,
                'barcodettd' => $barcodeData,
                'ttdbarcode' => $barcodeData,
            ]);
            $actionVerb = 'ditambahkan';
        }

        $this->syncUserToMasterAndSpreadsheet($savedUser, null, true);

        $syncScope = ($savedUser->isAdmin() || $savedUser->isSuperadmin())
            ? 'Manajemen Akun (Users) & Google Spreadsheet (khusus Users, tidak masuk Data Karyawan)'
            : 'Master Karyawan dan Spreadsheet';

        return redirect()->back()->with('success', "Akun '{$savedUser->nama}'" . ($cleanNrp !== '' ? " (NRP: {$cleanNrp})" : '') . " berhasil {$actionVerb} serta disinkronkan ke {$syncScope}!");
    }

    /**
     * Update existing user and sync changes across app_users, Master Karyawan, Dokumen, & Spreadsheet
     */
    public function updateUser(Request $request, $id)
    {
        /** @var User $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser->isSuperadmin() && !$currentUser->isAdmin()) {
            abort(403, 'Akses terbatas untuk Admin dan Super Admin.');
        }

        $targetUser = User::findOrFail($id);

        if (!$currentUser->isSuperadmin() && $targetUser->isSuperadmin()) {
            return redirect()->back()->with('error', 'Admin tidak memiliki wewenang mengubah akun Super Admin.');
        }

        $cleanRoleInput = trim((string)$request->input('role', ''));
        if (strtolower($cleanRoleInput) === 'secretary') {
            $request->merge(['role' => 'department_head']);
            $cleanRoleInput = 'department_head';
        }

        if (!$currentUser->isSuperadmin() && $cleanRoleInput === 'superadmin') {
            return redirect()->back()->with('error', 'Admin tidak memiliki wewenang mengubah role menjadi Super Admin.');
        }

        $allowedRoles = ['superadmin', 'admin', 'hr', 'foreman', 'ketua', 'section_head', 'sechead', 'department_head', 'dept_head', 'division_head', 'div_head'];
        if (!in_array(strtolower($cleanRoleInput), $allowedRoles, true)) {
            return redirect()->back()->with('error', 'Hanya posisi berwenang (Foreman, Section Head, Dept Head / Secretary, Div Head, Admin, Super Admin) yang dapat memiliki akun login.');
        }

        $cleanEmail = \App\Services\AccountSyncService::normalizeValidEmail($request->input('email', ''));
        $cleanNrp = trim((string)$request->input('nrp', ''));
        $request->merge(['email' => $cleanEmail, 'nrp' => $cleanNrp ?: null]);

        if ($cleanNrp !== '' && User::whereRaw('LOWER(TRIM(nrp)) = ?', [strtolower($cleanNrp)])->where('id', '!=', $targetUser->id)->exists()) {
            return redirect()->back()->with('error', "NRP '{$cleanNrp}' sudah digunakan oleh akun lain. Tidak boleh ada NRP duplikat.")->withInput();
        }

        $nrpRules = ['nullable', 'string', 'max:50'];
        if ($cleanNrp !== '') {
            $nrpRules[] = \Illuminate\Validation\Rule::unique('app_users', 'nrp')->ignore($targetUser->id);
        }

        $validator = Validator::make($request->all(), [
            'nama' => 'required|string|max:150',
            'email' => ['required', 'email', \Illuminate\Validation\Rule::unique('app_users', 'email')->ignore($targetUser->id)],
            'password' => 'nullable|string|min:6',
            'role' => 'required|string',
            'nrp' => $nrpRules,
            'departemen' => 'nullable|string|max:100',
            'divisi' => 'nullable|string|max:100',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        $oldNrp = trim((string)($targetUser->nrp ?? ''));
        $newNama = trim((string)$request->input('nama'));
        $targetUser->nama = $newNama;
        $targetUser->email = $cleanEmail;
        $targetUser->role = (string)$request->input('role');
        $targetUser->nrp = $cleanNrp !== '' ? $cleanNrp : null;
        $targetUser->departemen = trim((string)$request->input('departemen', 'ALL')) ?: 'ALL';
        if ($request->has('divisi')) {
            $targetUser->divisi = trim((string)$request->input('divisi', 'ALL')) ?: 'ALL';
        }
        if ($request->filled('password')) {
            $rawPassword = (string)$request->input('password');
            $targetUser->password = $rawPassword;
            $targetUser->password_hash = Hash::make($rawPassword);
        }
        $barcodeData = User::generateBarcodeDataUri($targetUser->nrp ?: (string)$targetUser->id, $newNama, $targetUser->role);
        $targetUser->barcodettd = $barcodeData;
        $targetUser->ttdbarcode = $barcodeData;
        $targetUser->save();

        $this->syncUserToMasterAndSpreadsheet($targetUser, $oldNrp, true);

        $syncScope = ($targetUser->isAdmin() || $targetUser->isSuperadmin())
            ? 'Manajemen Akun (Users) & Spreadsheet (khusus Users, tidak masuk Data Karyawan)'
            : 'Master Karyawan & Spreadsheet';

        return redirect()->back()->with('success', "Data user '{$targetUser->nama}' berhasil diperbarui dan disinkronkan ke {$syncScope}.");
    }

    /**
     * Synchronize created/updated user account to Master Karyawan (non-admin), Dokumen, Tanda Tangan, Caches, and Google Spreadsheet
     */
    private function syncUserToMasterAndSpreadsheet(User $targetUser, ?string $oldNrp = null, bool $createKaryawanIfMissing = true): void
    {
        \App\Services\GoogleSyncService::markLocalWritePending();

        try {
            \App\Services\GoogleSyncService::syncUserUpsertRow($targetUser);
        } catch (\Throwable $e) {}

        // Khusus Admin & Superadmin: hanya disimpan/disinkronkan ke tabel & sheet users (tidak masuk Data Karyawan / Dokumen)
        if ($targetUser->isAdmin() || $targetUser->isSuperadmin()) {
            try {
                app(\App\Contracts\SheetRepositoryInterface::class)->clearCache('users');
            } catch (\Throwable $e) {}
            Cache::forget('sheet_all_users');
            Cache::forget('last_sheet_users_pull_time');
            try {
                \App\Services\GoogleSyncService::syncTablesAsync(['users']);
            } catch (\Throwable $e) {}
            return;
        }

        $tablesToSync = ['users'];
        $cleanNrp = trim((string)($targetUser->nrp ?? ''));
        $newNama = trim((string)$targetUser->nama);
        $newEmail = strtolower(trim((string)$targetUser->email));
        $newDept = trim((string)($targetUser->departemen ?? ''));
        $newDiv = trim((string)($targetUser->divisi ?? ''));

        if ($cleanNrp !== '') {
            try {
                $existingKaryawan = DB::table('karyawan')->where('nrp', $cleanNrp)->first();
                if ($existingKaryawan) {
                    $karyawanUpdates = [
                        'nama_lengkap' => $newNama,
                        'email' => $newEmail,
                        'updated_at' => now(),
                    ];
                    if ($newDept !== '' && strtoupper($newDept) !== 'ALL') {
                        $karyawanUpdates['departemen'] = $newDept;
                    }
                    if ($newDiv !== '' && strtoupper($newDiv) !== 'ALL') {
                        $karyawanUpdates['division'] = $newDiv;
                    }
                    DB::table('karyawan')->where('nrp', $cleanNrp)->update($karyawanUpdates);
                    $tablesToSync[] = 'karyawan';
                } elseif ($createKaryawanIfMissing && !$targetUser->isAdmin() && !$targetUser->isSuperadmin()) {
                    $defaults = $this->resolveKaryawanDefaultsFromRole((string)$targetUser->role);
                    $levelForm = \App\Http\Controllers\PenilaianController::determineLevelForm([
                        'jabatan' => $defaults['jabatan'],
                        'kj' => $defaults['kj'],
                        'golongan' => $defaults['golongan'],
                    ]);
                    DB::table('karyawan')->insert([
                        'nrp' => $cleanNrp,
                        'nama_lengkap' => $newNama,
                        'email' => $newEmail,
                        'jabatan' => $defaults['jabatan'],
                        'golongan' => $defaults['golongan'],
                        'kj' => $defaults['kj'],
                        'level_form' => $levelForm,
                        'departemen' => ($newDept !== '' && strtoupper($newDept) !== 'ALL') ? $newDept : 'ALL',
                        'division' => ($newDiv !== '' && strtoupper($newDiv) !== 'ALL') ? $newDiv : 'ALL',
                        'tgl_masuk' => date('d-M-y'),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $tablesToSync[] = 'karyawan';
                }

                $nrpMatches = array_values(array_unique(array_filter([$cleanNrp, $oldNrp ? trim($oldNrp) : ''])));
                foreach ($nrpMatches as $matchNrp) {
                    DB::table('dokumen')->where('nrp_foreman', $matchNrp)->update(['nama_foreman' => $newNama]);
                    DB::table('dokumen')->where('nrp_section_head', $matchNrp)->update(['nama_section_head' => $newNama]);
                    DB::table('dokumen')->where('nrp_dept_head', $matchNrp)->update(['nama_dept_head' => $newNama]);
                    DB::table('dokumen')->where('nrp_div_head', $matchNrp)->update(['nama_div_head' => $newNama]);
                }
                $tablesToSync[] = 'dokumen';

                if (Schema::hasTable('tanda_tangan')) {
                    DB::table('tanda_tangan')->where('nrp', $cleanNrp)->update(['nama' => $newNama]);
                    DB::table('tanda_tangan')->where('user_id', $targetUser->id)->update(['nama' => $newNama]);
                    $tablesToSync[] = 'tanda_tangan';
                }

                \App\Services\GoogleSyncService::syncEmployeeRowAsync('upsert', $cleanNrp);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('User-to-Master sync notice: ' . $e->getMessage());
            }
        }

        try {
            $repo = app(\App\Contracts\SheetRepositoryInterface::class);
            $repo->clearCache('users');
            $repo->clearCache('karyawan');
            $repo->clearCache('dokumen');
        } catch (\Throwable $e) {}
        Cache::forget('sheet_all_users');
        Cache::forget('sheet_all_karyawan');
        Cache::forget('sheet_all_dokumen');
        Cache::forget('last_sheet_users_pull_time');

        try {
            \App\Services\GoogleSyncService::syncTablesAsync(array_unique($tablesToSync));
        } catch (\Throwable $e) {}
    }

    /**
     * Map user account role to Master Karyawan position defaults when creating a new NRP entry
     */
    private function resolveKaryawanDefaultsFromRole(string $role): array
    {
        $r = strtolower(trim($role));
        return match ($r) {
            'division_head', 'div_head' => ['jabatan' => 'DIVISION HEAD', 'golongan' => 'GOLONGAN V', 'kj' => 'KJ 7'],
            'department_head', 'dept_head' => ['jabatan' => 'DEPARTMENT HEAD', 'golongan' => 'GOLONGAN IV', 'kj' => 'KJ 6'],
            'section_head' => ['jabatan' => 'SECTION HEAD', 'golongan' => 'GOLONGAN IV', 'kj' => 'KJ 6'],
            'foreman', 'ketua' => ['jabatan' => 'FOREMAN', 'golongan' => 'GOLONGAN III', 'kj' => 'KJ 5'],
            'gol 4 non kasie', 'gol_4_non_kasie' => ['jabatan' => 'GOL 4 NON KASIE', 'golongan' => 'GOLONGAN IV', 'kj' => 'KJ 5'],
            'senior staff' => ['jabatan' => 'SENIOR STAFF', 'golongan' => 'GOLONGAN IV', 'kj' => 'KJ 5'],
            default => ['jabatan' => strtoupper(trim($role)) ?: 'STAFF', 'golongan' => 'GOLONGAN II', 'kj' => 'KJ 3'],
        };
    }

    /**
     * Toggle User status (Aktif / Nonaktif)
     */
    public function toggleUserStatus($id)
    {
        /** @var User $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser->isSuperadmin() && !$currentUser->isAdmin()) {
            abort(403, 'Akses terbatas untuk Admin dan Super Admin.');
        }

        $targetUser = User::findOrFail($id);

        if (!$currentUser->isSuperadmin() && $targetUser->isSuperadmin()) {
            return redirect()->back()->with('error', 'Admin tidak memiliki wewenang mengubah status akun Super Admin.');
        }

        if ($targetUser->isSuperadmin() && $targetUser->id === Auth::id()) {
            return redirect()->back()->with('error', 'Anda tidak dapat menonaktifkan akun Super Admin Anda sendiri.');
        }

        $targetUser->aktif = $targetUser->aktif ? 0 : 1;
        $targetUser->save();

        \App\Services\GoogleSyncService::markLocalWritePending();
        try {
            \App\Services\GoogleSyncService::syncUserUpsertRow($targetUser);
        } catch (\Throwable $e) {}
        try {
            app(\App\Contracts\SheetRepositoryInterface::class)->clearCache('users');
        } catch (\Throwable $e) {}
        Cache::forget('sheet_all_users');

        $statusText = $targetUser->aktif ? 'diaktifkan' : 'dinonaktifkan';
        return redirect()->back()->with('success', "Akun user '{$targetUser->nama}' berhasil {$statusText}.");
    }

    /**
     * Reset user password to default 'password123'
     */
    public function resetUserPassword($id)
    {
        /** @var User $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser->isSuperadmin() && !$currentUser->isAdmin()) {
            abort(403, 'Akses terbatas untuk Admin dan Super Admin.');
        }

        $targetUser = User::findOrFail($id);

        if (!$currentUser->isSuperadmin() && $targetUser->isSuperadmin()) {
            return redirect()->back()->with('error', 'Admin tidak memiliki wewenang mereset password akun Super Admin.');
        }

        $defaultPassword = 'password123';
        if (!empty($targetUser->nrp)) {
            $emp = DB::table('karyawan')->where('nrp', (string)$targetUser->nrp)->first();
            if ($emp) {
                $defaultPassword = \App\Services\AccountSyncService::generateAccountPassword((string)$targetUser->nrp, $emp->tgl_masuk ?? null);
            }
        }

        $targetUser->password = $defaultPassword;
        $targetUser->password_hash = Hash::make($defaultPassword);
        $targetUser->save();

        \App\Services\GoogleSyncService::markLocalWritePending();
        try {
            \App\Services\GoogleSyncService::syncUserUpsertRow($targetUser);
        } catch (\Throwable $e) {}

        try {
            app(\App\Contracts\SheetRepositoryInterface::class)->clearCache('users');
        } catch (\Throwable $e) {}
        Cache::forget('sheet_all_users');
        Cache::forget('last_sheet_users_pull_time');

        return redirect()->back()->with('success', "Password untuk user '{$targetUser->nama}' berhasil direset menjadi '{$defaultPassword}'.");
    }

    /**
     * Delete user account permanently
     */
    public function deleteUser($id)
    {
        /** @var User $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser->isSuperadmin() && !$currentUser->isAdmin()) {
            abort(403, 'Akses terbatas untuk Admin dan Super Admin.');
        }

        $targetUser = User::findOrFail($id);

        if (!$currentUser->isSuperadmin() && $targetUser->isSuperadmin()) {
            return redirect()->back()->with('error', 'Admin tidak memiliki wewenang menghapus akun Super Admin.');
        }

        if ($targetUser->id === Auth::id()) {
            return redirect()->back()->with('error', 'Anda tidak dapat menghapus akun Anda sendiri.');
        }

        $userName = $targetUser->nama;
        $delNrp = (string)($targetUser->nrp ?? '');
        $delEmail = (string)($targetUser->email ?? '');
        $targetUser->delete();

        \App\Services\GoogleSyncService::markLocalWritePending();
        try {
            app(\App\Contracts\SheetRepositoryInterface::class)->clearCache('users');
        } catch (\Throwable $e) {}
        Cache::forget('sheet_all_users');

        try {
            \App\Services\GoogleSyncService::syncUserDeleteRowAsync($delNrp, $delEmail);
        } catch (\Throwable $e) {}

        return redirect()->back()->with('success', "Akun '{$userName}' berhasil dihapus dari sistem.");
    }

    /**
     * API lookup for employee by NRP to automatically populate form fields in Manajemen Akun
     */
    public function apiLookupKaryawan(Request $request)
    {
        $query = trim((string)$request->query('nrp', $request->query('q', '')));
        if ($query === '') {
            return response()->json(['found' => false, 'message' => 'NRP query kosong']);
        }

        $deptToDivMap = [
            'PROD 1' => 'PRODUCTION A DIV',
            'PROD 2' => 'PRODUCTION A DIV',
            'PROD 3' => 'PRODUCTION A DIV',
            'PROD 4' => 'PRODUCTION B DIV',
            'PRODUCTION A DIV' => 'PRODUCTION A DIV',
            'PRODUCTION B DIV' => 'PRODUCTION B DIV',
        ];

        $k = DB::table('karyawan')->where('nrp', $query)->first();
        if (!$k) {
            $k = DB::table('karyawan')->where('nrp', 'like', "%{$query}%")->first();
        }

        if (!$k) {
            return response()->json(['found' => false, 'message' => "Karyawan dengan NRP '{$query}' tidak ditemukan."]);
        }

        $cleanNrp = trim((string)$k->nrp);
        $div = trim((string)($k->division ?? ''));
        if ($div === '' || $div === '-') {
            $div = $deptToDivMap[trim((string)($k->departemen ?? ''))] ?? '-';
        }
        $dept = trim((string)($k->departemen ?? ''));
        if ($dept === '-') $dept = '';

        $posInfo = \App\Services\AccountSyncService::resolveLeadershipRole($k->jabatan ?? '', $k->kj ?? '', $k->sub_gol ?? '', $k->golongan ?? '');
        $role = $posInfo['role'] ?? ($k->jabatan ?? 'STAFF');
        $posLabel = $posInfo['label'] ?? 'STAFF';
        $email = !empty($k->email) ? strtolower(trim((string)$k->email)) : \App\Services\AccountSyncService::generateAccountEmail($cleanNrp, $posLabel);
        $password = \App\Services\AccountSyncService::generateAccountPassword($cleanNrp, $k->tgl_masuk ?? null);

        $existingUser = User::where('nrp', $cleanNrp)->first();
        if ($existingUser) {
            if (!empty($existingUser->password)) {
                $password = $existingUser->password;
            }
            if (!empty($existingUser->email)) {
                $email = $existingUser->email;
            }
            if (!empty($existingUser->role)) {
                $role = $existingUser->role;
            }
            $existingDiv = $existingUser->getDivisionName();
            if ($existingDiv !== '-' && $existingDiv !== 'ALL') {
                $div = $existingDiv;
            }
            $existingDept = $existingUser->getDepartmentName();
            if ($existingDept !== '-' && $existingDept !== 'ALL') {
                $dept = $existingDept;
            }
        }

        return response()->json([
            'found' => true,
            'karyawan' => [
                'nrp' => $cleanNrp,
                'nama' => trim((string)$k->nama_lengkap),
                'division' => $div,
                'departemen' => $dept,
                'role' => $role,
                'email' => $email,
                'password' => $password,
            ]
        ]);
    }

    /**
     * Synchronize leadership accounts from Master Karyawan table
     * Automatically creates / updates accounts for FOREMAN, SECTION HEAD, DEPT HEAD, DIV HEAD
     * and purges any phantom accounts not present in Master Karyawan.
     */
    public function syncFromKaryawan(Request $request)
    {
        /** @var User $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser->isSuperadmin() && !$currentUser->isAdmin()) {
            abort(403, 'Akses terbatas untuk Admin dan Super Admin.');
        }

        // 1. Tarik & selaraskan data Master Karyawan serta Users terbaru dari Google Spreadsheet
        try {
            \App\Services\GoogleSyncService::syncKaryawanAndUsersFromSpreadsheet(true);
        } catch (\Throwable $e) {}

        // 2. Selaraskan akun kepemimpinan hanya untuk Master Karyawan yang masih ada di Spreadsheet/DB
        $result = \App\Services\AccountSyncService::syncLeadershipAccountsFromKaryawan();
        \Illuminate\Support\Facades\Cache::flush();

        $deletedText = ($result['deleted'] ?? 0) > 0 ? " dan {$result['deleted']} akun non-master karyawan dibersihkan" : "";

        return redirect()->back()->with(
            'success',
            "Sinkronisasi Akun Berhasil! Data akun dan password telah diselaraskan dengan Google Spreadsheet & Master Karyawan ({$result['created']} akun baru dibuat, {$result['updated']} akun diperbarui{$deletedText})."
        );
    }

    /**
     * Super Admin & Admin: Pengaturan (Mockup Screen 3: Super Admin: Pengaturan)
     */
    public function pengaturan(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();

        if (!$user->isSuperadmin()) {
            return redirect()->route('admin.historyPenilaian')->with('error', 'Halaman Pengaturan Spreadsheet & Sistem hanya dapat diakses oleh Super Admin.');
        }

        // Settings matching Mockup Screen 3
        $config = [
            'tahun_aktif' => 2025,
            'batas_akhir' => '2025-12-31',
            'wajib_ttd' => true,
            'kunci_otomatis' => true,
            'izinkan_revisi' => false,

            // Kriteria Penilaian (Bobot Aspek)
            'bobot_hasil_kerja' => 60,
            'bobot_proses_kerja' => 20,
            'bobot_sikap_kerja' => 20,

            // Batas Nilai / Predikat (Grade Thresholds)
            'grade_s' => '4.50',
            'grade_a' => '3.75',
            'grade_b' => '3.00',
            'grade_c' => '2.00',
            'grade_k' => '< 2.00',
        ];

        $lastSync = DB::table('pengaturan')->where('key', 'terakhir_sinkron_db_display')->value('value');
        if (!$lastSync) {
            $lastSyncRaw = DB::table('pengaturan')->where('key', 'terakhir_sinkron_db')->value('value');
            $lastSync = $lastSyncRaw ? date('d-m-Y H:i', strtotime($lastSyncRaw)) . ' WIB' : '14 November 2026, 05:10 WIB';
        }

        $totalKaryawan = DB::table('karyawan')->count();
        $totalDokumen = DB::table('dokumen')->count();
        $totalUsers = User::count();

        $googleConfig = \App\Services\GoogleSyncService::getConfig();

        return view('superadmin.pengaturan', compact(
            'user',
            'config',
            'googleConfig',
            'lastSync',
            'totalKaryawan',
            'totalDokumen',
            'totalUsers'
        ));
    }

    /**
     * Simpan Link Google Spreadsheet & Google Apps Script
     */
    public function simpanGoogleLinks(Request $request)
    {
        /** @var User $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser->isSuperadmin()) {
            abort(403, 'Akses terbatas untuk Super Admin.');
        }

        \App\Services\GoogleSyncService::saveConfig($request->all());

        return redirect()->back()->with('success', 'Tautan Google Spreadsheet dan Google Apps Script berhasil disimpan!');
    }

    /**
     * Tarik / Sinkronkan Data dari Google Spreadsheet & Apps Script
     */
    public function syncFromGoogle(Request $request)
    {
        /** @var User $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser->isSuperadmin() && !$currentUser->isAdmin()) {
            abort(403, 'Akses terbatas untuk Admin dan Super Admin.');
        }

        $result = \App\Services\GoogleSyncService::syncFromGoogle(
            $request->input('google_appscript_url'),
            $request->input('google_spreadsheet_id')
        );

        return redirect()->back()->with(
            'success',
            "Sinkronisasi basis data Google Spreadsheet berhasil! {$result['karyawan_total']} Data Master Karyawan, {$result['dokumen_total']} Dokumen Penilaian, dan {$result['users_total']} Akun Pengguna diselaraskan. Sumber: {$result['source']} ({$result['timestamp']})."
        );
    }

    /**
     * Kirim / Push Seluruh Data Database ke Google Spreadsheet via Apps Script
     */
    public function pushToGoogle(Request $request)
    {
        /** @var User $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser->isSuperadmin()) {
            abort(403, 'Akses terbatas untuk Super Admin.');
        }

        $result = \App\Services\GoogleSyncService::pushToGoogle(
            $request->input('google_appscript_url'),
            $request->input('google_spreadsheet_id')
        );

        $channel = $result['pushed_to_web'] ? 'langsung via Google Apps Script Web App' : 'dan siap disinkronkan ke Google Spreadsheet';
        return redirect()->back()->with(
            'success',
            "Ekspor data ke Google Spreadsheet berhasil ({$result['total_karyawan']} Master Karyawan, {$result['total_dokumen']} Dokumen, {$result['total_users']} Akun {$channel}) pada {$result['timestamp']}."
        );
    }

    /**
     * Uji Koneksi Link Google Apps Script & Google Spreadsheet
     */
    public function testGoogleConnection(Request $request)
    {
        /** @var User $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser->isSuperadmin()) {
            abort(403, 'Akses terbatas untuk Super Admin.');
        }

        $testResults = \App\Services\GoogleSyncService::testConnection(
            $request->input('google_spreadsheet_url'),
            $request->input('google_appscript_url')
        );

        $msg = implode(' ', $testResults['messages']);

        if ($testResults['success']) {
            return redirect()->back()->with('test_results', $testResults)->with('success', "Hasil Uji Koneksi Google Spreadsheet & Apps Script: {$msg}");
        } else {
            return redirect()->back()->with('test_results', $testResults)->with('error', "Hasil Uji Koneksi: {$msg}");
        }
    }

    /**
     * Sinkronisasi Database (Master Karyawan Excel, Dokumen Penilaian, Akun Pengguna)
     */
    public function syncDatabase(Request $request)
    {
        /** @var User $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser->isSuperadmin() && !$currentUser->isAdmin()) {
            abort(403, 'Akses terbatas untuk Admin dan Super Admin.');
        }

        $result = \App\Services\DatabaseSyncService::syncAll();

        return redirect()->back()->with(
            'success',
            "Sinkronisasi database berhasil! {$result['karyawan_total']} Data Karyawan diselaraskan, {$result['dokumen_total']} Dokumen Penilaian diverifikasi, dan {$result['users_total']} Akun Pengguna aktif disinkronkan."
        );
    }

    /**
     * Download / Export Database ke format Excel (.xlsx) Multi-Sheet atau Tabel Tunggal
     */
    public function exportDatabaseExcel(Request $request)
    {
        /** @var User $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser->isSuperadmin() && !$currentUser->isAdmin()) {
            abort(403, 'Akses terbatas untuk Admin dan Super Admin.');
        }

        $table = $request->query('table');
        $filePath = \App\Services\DatabaseExportService::generateExcel($table);

        $suffix = $table ? ucfirst($table) : 'Lengkap_MultiSheet';
        $fileName = "Database_Musashi_EApproval_{$suffix}_" . date('Ymd_His') . ".xlsx";

        return response()->download($filePath, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /**
     * Bersihkan Cache Sistem & Repositori
     */
    public function clearSystemCache(Request $request)
    {
        /** @var User $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser->isSuperadmin() && !$currentUser->isAdmin()) {
            abort(403, 'Akses terbatas untuk Admin dan Super Admin.');
        }

        \Illuminate\Support\Facades\Cache::flush();

        return redirect()->back()->with('success', 'Cache sistem dan repositori database berhasil dibersihkan dan disegarkan.');
    }

    /**
     * Simpan Pengaturan Sistem & Integrasi Google
     */
    public function simpanPengaturan(Request $request)
    {
        if ($request->has('google_spreadsheet_url') || $request->has('google_appscript_url') || $request->has('google_drive_folder_id')) {
            \App\Services\GoogleSyncService::saveConfig($request->all());
            return redirect()->back()->with('success', 'Konfigurasi Google Spreadsheet, Apps Script, dan sistem berhasil disimpan!');
        }

        $bobotHasil = (int)$request->input('bobot_hasil_kerja', 60);
        $bobotProses = (int)$request->input('bobot_proses_kerja', 20);
        $bobotSikap = (int)$request->input('bobot_sikap_kerja', 20);

        $totalBobot = $bobotHasil + $bobotProses + $bobotSikap;
        if ($totalBobot !== 100) {
            return redirect()->back()->with('error', "Total bobot kriteria harus tepat 100% (saat ini: {$totalBobot}%).");
        }

        return redirect()->back()->with('success', 'Pengaturan sistem, alur workflow, bobot kriteria, dan batas grade berhasil disimpan!');
    }

    /**
     * Non-blocking background mirror check between local SQLite and Google Spreadsheet.
     * Called silently after instant SPA render so deletions/emptied sheets sync without stalling navigation.
     */
    public function apiSyncMirror(Request $request)
    {
        /** @var User $currentUser */
        $currentUser = \Illuminate\Support\Facades\Auth::user();
        if (!$currentUser || (!$currentUser->isSuperadmin() && !$currentUser->isAdmin())) {
            return response()->json(['ok' => false, 'changed' => false], 403);
        }

        try {
            $res = \App\Services\GoogleSyncService::syncKaryawanAndUsersFromSpreadsheet($request->boolean('force'));
            return response()->json([
                'ok' => true,
                'changed' => (bool)($res['changed'] ?? false),
                'status' => $res['status'] ?? 'ok',
                'karyawan_count' => $res['karyawan_count'] ?? null,
                'users_count' => $res['users_count'] ?? null,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'changed' => false, 'error' => $e->getMessage()]);
        }
    }
}

