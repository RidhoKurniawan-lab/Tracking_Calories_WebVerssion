import { useState } from 'react';
import { Head, router, useForm, usePage } from '@inertiajs/react';

const formatInt = (val) => new Intl.NumberFormat('id-ID').format(Number(val || 0));
const formatKm = (val) => Number(val || 0).toFixed(2);

export default function Dashboard({ tracker, configError }) {
    const { flash } = usePage().props;
    const [activeTab, setActiveTab] = useState('daily');
    const [dateFilter, setDateFilter] = useState('');
    const [refreshing, setRefreshing] = useState(false);

    const today = tracker?.today ?? { date: '', calories_in: 0, steps: 0, distance_km: 0 };
    const avg7d = tracker?.avg_7d ?? { calories_in: 0, steps: 0, distance_km: 0, days: 0 };

    const workoutForm = useForm({
        date: today.date || '',
        steps: today.steps ? String(today.steps) : '',
        distance_km: today.distance_km ? String(today.distance_km) : '',
    });

    const caloriesForm = useForm({
        calories: '',
        datetime: '',
    });

    const foodAiForm = useForm({
        description: '',
        datetime: '',
    });

    const handleRefresh = () => {
        setRefreshing(true);
        router.post(
            '/refresh',
            {},
            {
                preserveScroll: true,
                onFinish: () => setRefreshing(false),
            }
        );
    };

    const submitWorkout = (e) => {
        e.preventDefault();
        workoutForm.post('/log/workout', {
            preserveScroll: true,
        });
    };

    const submitCalories = (e) => {
        e.preventDefault();
        caloriesForm.post('/log/calories', {
            preserveScroll: true,
            onSuccess: () => caloriesForm.reset('calories'),
        });
    };

    const submitFoodAi = (e) => {
        e.preventDefault();
        foodAiForm.post('/log/food-ai', {
            preserveScroll: true,
            onSuccess: () => foodAiForm.reset('description'),
        });
    };

    const filterRows = (rows) => {
        const q = dateFilter.trim();
        if (!q) return rows;
        return rows.filter((r) => (r.date || r.timestamp || '').includes(q));
    };

    const dailyRows = filterRows(tracker?.daily_summary ?? []);
    const inRows = filterRows(tracker?.in_logs ?? []);
    const outRows = filterRows(tracker?.out_logs ?? []);

    return (
        <>
            <Head title="Dashboard" />

            <div className="min-h-screen bg-zinc-50 text-zinc-900">
                <div className="mx-auto max-w-5xl px-4 py-6 sm:px-6">
                    {/* Top Header */}
                    <header className="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200 pb-4">
                        <div>
                            <h1 className="text-lg font-semibold tracking-tight text-zinc-900">
                                Calories &amp; Activity Tracker
                            </h1>
                            <p className="mt-0.5 text-xs text-zinc-500">
                                Sheet: <span className="font-mono text-zinc-700">{tracker?.spreadsheet_name || 'OMAD_Tracker'}</span>
                                {tracker?.fetched_at && (
                                    <span className="ml-3">Sinkron: {tracker.fetched_at}</span>
                                )}
                            </p>
                        </div>

                        <button
                            type="button"
                            onClick={handleRefresh}
                            disabled={refreshing}
                            className="border border-zinc-300 bg-white px-3 py-1.5 text-xs font-medium text-zinc-800 hover:bg-zinc-100 disabled:opacity-50"
                        >
                            {refreshing ? 'Menyegarkan...' : 'Refresh Sheet'}
                        </button>
                    </header>

                    {/* Alerts */}
                    {(configError || flash?.error) && (
                        <div className="mt-4 border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-800">
                            {configError || flash.error}
                        </div>
                    )}

                    {flash?.status && (
                        <div className="mt-4 border border-zinc-300 bg-white px-3 py-2 text-xs text-zinc-800">
                            {flash.status}
                        </div>
                    )}

                    {/* Daily Summary Strip */}
                    <section className="mt-5 grid grid-cols-2 gap-px border border-zinc-200 bg-zinc-200 sm:grid-cols-4">
                        <div className="bg-white p-3.5">
                            <div className="text-[11px] uppercase tracking-wider text-zinc-500">
                                Kalori Hari Ini ({today.date || '-'})
                            </div>
                            <div className="mt-1 text-xl font-semibold tabular-nums text-zinc-900">
                                {formatInt(today.calories_in)} <span className="text-xs font-normal text-zinc-500">kcal</span>
                            </div>
                        </div>

                        <div className="bg-white p-3.5">
                            <div className="text-[11px] uppercase tracking-wider text-zinc-500">
                                Steps Hari Ini
                            </div>
                            <div className="mt-1 text-xl font-semibold tabular-nums text-zinc-900">
                                {formatInt(today.steps)}
                            </div>
                        </div>

                        <div className="bg-white p-3.5">
                            <div className="text-[11px] uppercase tracking-wider text-zinc-500">
                                Jarak Hari Ini
                            </div>
                            <div className="mt-1 text-xl font-semibold tabular-nums text-zinc-900">
                                {formatKm(today.distance_km)} <span className="text-xs font-normal text-zinc-500">km</span>
                            </div>
                        </div>

                        <div className="bg-white p-3.5">
                            <div className="text-[11px] uppercase tracking-wider text-zinc-500">
                                Rata-rata {avg7d.days || 0} Hari
                            </div>
                            <div className="mt-1 text-sm font-medium tabular-nums text-zinc-800">
                                {formatInt(avg7d.calories_in)} kcal &middot; {formatInt(avg7d.steps)} steps
                            </div>
                            <div className="mt-0.5 text-xs tabular-nums text-zinc-500">
                                {formatKm(avg7d.distance_km)} km / hari
                            </div>
                        </div>
                    </section>

                    {/* Quick AI Food Parser */}
                    <section className="mt-5">
                        <form onSubmit={submitFoodAi} className="border border-zinc-200 bg-white p-4">
                            <div className="mb-2.5 flex items-center justify-between border-b border-zinc-100 pb-2">
                                <h2 className="text-sm font-semibold text-zinc-900">Catat Makanan Cepat (AI Parser)</h2>
                                <span className="font-mono text-[11px] text-zinc-500">Sheet: IN</span>
                            </div>

                            <div className="flex flex-col gap-2.5 sm:flex-row sm:items-end">
                                <div className="flex-1">
                                    <label className="block text-xs text-zinc-600">Deskripsi Makanan</label>
                                    <input
                                        type="text"
                                        required
                                        maxLength="500"
                                        placeholder="nasi putih 200g, dada ayam air fryer 150g, 2 telur rebus"
                                        value={foodAiForm.data.description}
                                        onChange={(e) => foodAiForm.setData('description', e.target.value)}
                                        className="mt-1 w-full border border-zinc-300 bg-white px-2.5 py-1.5 text-xs focus:border-zinc-900 focus:outline-none"
                                    />
                                </div>
                                <div className="sm:w-44">
                                    <label className="block text-xs text-zinc-600">Waktu (opsional)</label>
                                    <input
                                        type="datetime-local"
                                        value={foodAiForm.data.datetime}
                                        onChange={(e) => foodAiForm.setData('datetime', e.target.value)}
                                        className="mt-1 w-full border border-zinc-300 bg-white px-2.5 py-1.5 text-xs tabular-nums focus:border-zinc-900 focus:outline-none"
                                    />
                                </div>
                                <button
                                    type="submit"
                                    disabled={foodAiForm.processing}
                                    className="bg-zinc-900 px-3.5 py-1.5 text-xs font-medium text-white hover:bg-zinc-800 disabled:opacity-50"
                                >
                                    {foodAiForm.processing ? 'Menganalisis...' : 'Analisis & Catat'}
                                </button>
                            </div>

                            {foodAiForm.errors.description && (
                                <p className="mt-2 text-xs text-red-700">{foodAiForm.errors.description}</p>
                            )}
                        </form>
                    </section>

                    {/* Input Forms */}
                    <section className="mt-5 grid grid-cols-1 gap-4 md:grid-cols-2">
                        {/* Workout Form (OUT) */}
                        <form onSubmit={submitWorkout} className="border border-zinc-200 bg-white p-4">
                            <div className="mb-3 flex items-center justify-between border-b border-zinc-100 pb-2">
                                <h2 className="text-sm font-semibold text-zinc-900">Catat / Update Workout</h2>
                                <span className="font-mono text-[11px] text-zinc-500">Sheet: OUT</span>
                            </div>

                            <div className="grid grid-cols-3 gap-3">
                                <div>
                                    <label className="block text-xs text-zinc-600">Tanggal</label>
                                    <input
                                        type="date"
                                        value={workoutForm.data.date}
                                        onChange={(e) => workoutForm.setData('date', e.target.value)}
                                        className="mt-1 w-full border border-zinc-300 bg-white px-2.5 py-1.5 text-xs tabular-nums focus:border-zinc-900 focus:outline-none"
                                    />
                                </div>
                                <div>
                                    <label className="block text-xs text-zinc-600">Steps</label>
                                    <input
                                        type="number"
                                        min="0"
                                        step="1"
                                        required
                                        placeholder="8500"
                                        value={workoutForm.data.steps}
                                        onChange={(e) => workoutForm.setData('steps', e.target.value)}
                                        className="mt-1 w-full border border-zinc-300 bg-white px-2.5 py-1.5 text-xs tabular-nums focus:border-zinc-900 focus:outline-none"
                                    />
                                </div>
                                <div>
                                    <label className="block text-xs text-zinc-600">Jarak (km)</label>
                                    <input
                                        type="number"
                                        min="0"
                                        step="0.001"
                                        required
                                        placeholder="6.25"
                                        value={workoutForm.data.distance_km}
                                        onChange={(e) => workoutForm.setData('distance_km', e.target.value)}
                                        className="mt-1 w-full border border-zinc-300 bg-white px-2.5 py-1.5 text-xs tabular-nums focus:border-zinc-900 focus:outline-none"
                                    />
                                </div>
                            </div>

                            {(workoutForm.errors.steps || workoutForm.errors.distance_km || workoutForm.errors.date) && (
                                <p className="mt-2 text-xs text-red-700">
                                    {workoutForm.errors.date || workoutForm.errors.steps || workoutForm.errors.distance_km}
                                </p>
                            )}

                            <div className="mt-3 flex items-center justify-between">
                                <span className="text-[11px] text-zinc-500">
                                    Upsert 1 baris per tanggal
                                </span>
                                <button
                                    type="submit"
                                    disabled={workoutForm.processing}
                                    className="bg-zinc-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-zinc-800 disabled:opacity-50"
                                >
                                    {workoutForm.processing ? 'Menyimpan...' : 'Simpan Workout'}
                                </button>
                            </div>
                        </form>

                        {/* Calories Form (IN) */}
                        <form onSubmit={submitCalories} className="border border-zinc-200 bg-white p-4">
                            <div className="mb-3 flex items-center justify-between border-b border-zinc-100 pb-2">
                                <h2 className="text-sm font-semibold text-zinc-900">Catat Kalori Masuk</h2>
                                <span className="font-mono text-[11px] text-zinc-500">Sheet: IN</span>
                            </div>

                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block text-xs text-zinc-600">Kalori (kcal)</label>
                                    <input
                                        type="number"
                                        min="0"
                                        step="1"
                                        required
                                        placeholder="1250"
                                        value={caloriesForm.data.calories}
                                        onChange={(e) => caloriesForm.setData('calories', e.target.value)}
                                        className="mt-1 w-full border border-zinc-300 bg-white px-2.5 py-1.5 text-xs tabular-nums focus:border-zinc-900 focus:outline-none"
                                    />
                                </div>
                                <div>
                                    <label className="block text-xs text-zinc-600">Waktu (opsional)</label>
                                    <input
                                        type="datetime-local"
                                        value={caloriesForm.data.datetime}
                                        onChange={(e) => caloriesForm.setData('datetime', e.target.value)}
                                        className="mt-1 w-full border border-zinc-300 bg-white px-2 py-1.5 text-xs tabular-nums focus:border-zinc-900 focus:outline-none"
                                    />
                                </div>
                            </div>

                            {caloriesForm.errors.calories && (
                                <p className="mt-2 text-xs text-red-700">{caloriesForm.errors.calories}</p>
                            )}

                            <div className="mt-3 flex items-center justify-between">
                                <span className="text-[11px] text-zinc-500">
                                    Kosongkan waktu untuk catat saat ini
                                </span>
                                <button
                                    type="submit"
                                    disabled={caloriesForm.processing}
                                    className="bg-zinc-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-zinc-800 disabled:opacity-50"
                                >
                                    {caloriesForm.processing ? 'Menyimpan...' : 'Tambah Kalori'}
                                </button>
                            </div>
                        </form>
                    </section>

                    {/* Data Table Section */}
                    <section className="mt-5 border border-zinc-200 bg-white">
                        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-zinc-200 px-4 py-2.5">
                            <div className="flex items-center gap-1">
                                {[
                                    { key: 'daily', label: `Ringkasan Harian (${dailyRows.length})` },
                                    { key: 'in', label: `Log Kalori / IN (${inRows.length})` },
                                    { key: 'out', label: `Log Workout / OUT (${outRows.length})` },
                                ].map((tab) => (
                                    <button
                                        key={tab.key}
                                        type="button"
                                        onClick={() => setActiveTab(tab.key)}
                                        className={`px-2.5 py-1 text-xs font-medium ${
                                            activeTab === tab.key
                                                ? 'bg-zinc-900 text-white'
                                                : 'text-zinc-600 hover:bg-zinc-100 hover:text-zinc-900'
                                        }`}
                                    >
                                        {tab.label}
                                    </button>
                                ))}
                            </div>

                            <input
                                type="text"
                                placeholder="Filter tanggal (YYYY-MM)"
                                value={dateFilter}
                                onChange={(e) => setDateFilter(e.target.value)}
                                className="w-48 border border-zinc-300 bg-white px-2.5 py-1 text-xs tabular-nums focus:border-zinc-900 focus:outline-none"
                            />
                        </div>

                        <div className="overflow-x-auto">
                            {activeTab === 'daily' && (
                                <table className="w-full border-collapse text-left text-xs">
                                    <thead>
                                        <tr className="border-b border-zinc-200 bg-zinc-50 text-zinc-600">
                                            <th className="px-4 py-2.5 font-medium">Tanggal</th>
                                            <th className="px-4 py-2.5 text-right font-medium">Kalori Masuk (kcal)</th>
                                            <th className="px-4 py-2.5 text-right font-medium">Steps</th>
                                            <th className="px-4 py-2.5 text-right font-medium">Jarak (km)</th>
                                            <th className="px-4 py-2.5 text-right font-medium">Update Workout</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {dailyRows.length === 0 ? (
                                            <tr>
                                                <td colSpan="5" className="px-4 py-6 text-center text-zinc-500">
                                                    Belum ada data.
                                                </td>
                                            </tr>
                                        ) : (
                                            dailyRows.map((row) => (
                                                <tr key={row.date} className="border-t border-zinc-100 hover:bg-zinc-50">
                                                    <td className="px-4 py-2 font-mono text-zinc-900">{row.date}</td>
                                                    <td className="px-4 py-2 text-right tabular-nums text-zinc-900">
                                                        {formatInt(row.calories_in)}
                                                    </td>
                                                    <td className="px-4 py-2 text-right tabular-nums text-zinc-900">
                                                        {formatInt(row.steps)}
                                                    </td>
                                                    <td className="px-4 py-2 text-right tabular-nums text-zinc-900">
                                                        {formatKm(row.distance_km)}
                                                    </td>
                                                    <td className="px-4 py-2 text-right font-mono text-zinc-500">
                                                        {row.workout_updated_at || '-'}
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            )}

                            {activeTab === 'in' && (
                                <table className="w-full border-collapse text-left text-xs">
                                    <thead>
                                        <tr className="border-b border-zinc-200 bg-zinc-50 text-zinc-600">
                                            <th className="px-4 py-2.5 font-medium">Waktu</th>
                                            <th className="px-4 py-2.5 text-right font-medium">Kalori (kcal)</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {inRows.length === 0 ? (
                                            <tr>
                                                <td colSpan="2" className="px-4 py-6 text-center text-zinc-500">
                                                    Belum ada log kalori.
                                                </td>
                                            </tr>
                                        ) : (
                                            inRows.map((row) => (
                                                <tr key={`${row.row}-${row.timestamp}`} className="border-t border-zinc-100 hover:bg-zinc-50">
                                                    <td className="px-4 py-2 font-mono text-zinc-900">{row.timestamp}</td>
                                                    <td className="px-4 py-2 text-right tabular-nums text-zinc-900">
                                                        {formatInt(row.calories)}
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            )}

                            {activeTab === 'out' && (
                                <table className="w-full border-collapse text-left text-xs">
                                    <thead>
                                        <tr className="border-b border-zinc-200 bg-zinc-50 text-zinc-600">
                                            <th className="px-4 py-2.5 font-medium">Waktu Catat</th>
                                            <th className="px-4 py-2.5 text-right font-medium">Steps</th>
                                            <th className="px-4 py-2.5 text-right font-medium">Jarak (km)</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {outRows.length === 0 ? (
                                            <tr>
                                                <td colSpan="3" className="px-4 py-6 text-center text-zinc-500">
                                                    Belum ada log workout.
                                                </td>
                                            </tr>
                                        ) : (
                                            outRows.map((row) => (
                                                <tr key={`${row.row}-${row.timestamp}`} className="border-t border-zinc-100 hover:bg-zinc-50">
                                                    <td className="px-4 py-2 font-mono text-zinc-900">{row.timestamp}</td>
                                                    <td className="px-4 py-2 text-right tabular-nums text-zinc-900">
                                                        {formatInt(row.steps)}
                                                    </td>
                                                    <td className="px-4 py-2 text-right tabular-nums text-zinc-900">
                                                        {formatKm(row.distance_km)}
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            )}
                        </div>
                    </section>
                </div>
            </div>
        </>
    );
}
