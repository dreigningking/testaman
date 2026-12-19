import React, { useState, useEffect } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { 
  FolderKanban, 
  Building2,
  Smartphone, 
  CheckSquare, 
  Users, 
  FileText, 
  AlertCircle, 
  Bell, 
  User, 
  LogOut, 
  ChevronDown, 
  Menu, 
  X,
  Plus,
  ShieldCheck,
  PlayCircle,
  LayoutDashboard,
  Sparkles,
  Palette,
  Sun,
  Moon,
  Zap,
  Trees,
  Compass
} from 'lucide-react';

interface Props {
    header?: React.ReactNode;
    children: React.ReactNode;
    project?: any;
    userRole?: string;
    allProjects?: Array<{ id: number; slug: string; name: string; role: string }>;
}

export default function Authenticated({
    header,
    children,
    project,
    userRole,
    allProjects = []
}: Props) {
    const { auth, flash, unreadNotificationCount }: any = usePage().props;
    const user = auth.user;
    
    const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
    const [projectDropdownOpen, setProjectDropdownOpen] = useState(false);
    const [userDropdownOpen, setUserDropdownOpen] = useState(false);
    const [themeDropdownOpen, setThemeDropdownOpen] = useState(false);

    const [currentTheme, setCurrentTheme] = useState<string>(() => {
        if (typeof window !== 'undefined') {
            return localStorage.getItem('app_theme') || 'dark';
        }
        return 'dark';
    });

    useEffect(() => {
        document.documentElement.setAttribute('data-theme', currentTheme);
        localStorage.setItem('app_theme', currentTheme);
    }, [currentTheme]);

    return (
        <div className="min-h-screen bg-slate-950 text-slate-100 font-sans antialiased selection:bg-indigo-500 selection:text-white relative overflow-x-hidden">
            {/* Ambient Background Glow Gradients */}
            <div className="fixed inset-0 pointer-events-none z-0 overflow-hidden">
                <div className="absolute -top-40 -left-40 w-96 h-96 bg-indigo-600/15 rounded-full blur-3xl" />
                <div className="absolute top-1/3 -right-40 w-96 h-96 bg-purple-600/10 rounded-full blur-3xl" />
                <div className="absolute -bottom-40 left-1/3 w-96 h-96 bg-blue-600/10 rounded-full blur-3xl" />
            </div>

            {/* Flash Alert Banner */}
            {flash?.success && (
                <div className="relative z-50 bg-gradient-to-r from-emerald-500/10 via-emerald-500/20 to-emerald-500/10 border-b border-emerald-500/30 text-emerald-300 px-4 py-2.5 text-xs font-semibold text-center flex items-center justify-center space-x-2 animate-in fade-in duration-200">
                    <CheckSquare className="w-4 h-4 text-emerald-400" />
                    <span>{flash.success}</span>
                </div>
            )}
            {flash?.status && (
                <div className="relative z-50 bg-gradient-to-r from-indigo-500/10 via-indigo-500/20 to-indigo-500/10 border-b border-indigo-500/30 text-indigo-300 px-4 py-2.5 text-xs font-semibold text-center flex items-center justify-center space-x-2 animate-in fade-in duration-200">
                    <span>{flash.status}</span>
                </div>
            )}
            {flash?.error && (
                <div className="relative z-50 bg-gradient-to-r from-rose-500/10 via-rose-500/20 to-rose-500/10 border-b border-rose-500/30 text-rose-300 px-4 py-2.5 text-xs font-semibold text-center flex items-center justify-center space-x-2 animate-in fade-in duration-200">
                    <AlertCircle className="w-4 h-4 text-rose-400" />
                    <span>{flash.error}</span>
                </div>
            )}

            {/* Main Header Nav */}
            <nav className="sticky top-0 z-40 bg-slate-950/80 backdrop-blur-xl border-b border-slate-800/70 shadow-xl shadow-slate-950/50">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="flex items-center justify-between h-16">
                        
                        {/* Brand & Project Switcher */}
                        <div className="flex items-center space-x-6">
                            <Link href={route('dashboard')} className="flex items-center space-x-3 group">
                                <div className="w-10 h-10 rounded-2xl bg-gradient-to-tr from-indigo-600 via-indigo-500 to-purple-500 flex items-center justify-center shadow-lg shadow-indigo-500/30 group-hover:scale-105 group-hover:shadow-indigo-500/40 transition-all duration-200">
                                    <FolderKanban className="w-5 h-5 text-white" />
                                </div>
                                <div className="flex flex-col">
                                    <span className="brand-logo-title font-extrabold text-lg tracking-tight">
                                        Testaman
                                    </span>
                                    <span className="text-[9px] font-bold text-indigo-400 uppercase tracking-widest -mt-1">
                                        Platform
                                    </span>
                                </div>
                            </Link>

                            {/* Active Project Dropdown Switcher */}
                            {project && (
                                <div className="relative">
                                    {allProjects.length > 0 ? (
                                        <>
                                            <button
                                                onClick={() => setProjectDropdownOpen(!projectDropdownOpen)}
                                                className="flex items-center space-x-2.5 bg-slate-900/80 hover:bg-slate-800 border border-slate-800 hover:border-slate-700 rounded-xl px-3.5 py-1.5 text-xs font-semibold text-slate-200 shadow-inner transition-all"
                                            >
                                                <span className="max-w-[140px] truncate">{project.name}</span>
                                                {userRole && (
                                                    <span className={`px-2 py-0.5 rounded-md text-[10px] font-extrabold tracking-wider uppercase border ${
                                                        userRole === 'ADMIN' ? 'bg-purple-500/15 text-purple-300 border-purple-500/30' :
                                                        userRole === 'DEVELOPER' ? 'bg-amber-500/15 text-amber-300 border-amber-500/30' :
                                                        'bg-indigo-500/15 text-indigo-300 border-indigo-500/30'
                                                    }`}>
                                                        {userRole}
                                                    </span>
                                                )}
                                                <ChevronDown className="w-3.5 h-3.5 text-slate-400" />
                                            </button>

                                            {projectDropdownOpen && (
                                                <div className="absolute left-0 mt-2 w-64 rounded-2xl bg-slate-900/95 border border-slate-800 shadow-2xl backdrop-blur-xl py-2 z-50 animate-in fade-in slide-in-from-top-2 duration-150">
                                                    <div className="px-3 py-1.5 text-[10px] font-extrabold text-slate-500 uppercase tracking-wider">
                                                        Switch Project Scope
                                                    </div>
                                                    <div className="max-h-56 overflow-y-auto">
                                                        {allProjects.map((p) => (
                                                            <Link
                                                                key={p.id}
                                                                href={route('projects.show', p.slug)}
                                                                onClick={() => setProjectDropdownOpen(false)}
                                                                className={`flex items-center justify-between px-3 py-2 text-xs hover:bg-slate-800/80 transition-colors ${
                                                                    p.id === project.id ? 'text-indigo-400 font-bold bg-indigo-500/10' : 'text-slate-300'
                                                                }`}
                                                            >
                                                                <span className="truncate">{p.name}</span>
                                                                <span className="text-[9px] uppercase text-slate-500 font-mono font-bold">{p.role}</span>
                                                            </Link>
                                                        ))}
                                                    </div>
                                                    <div className="border-t border-slate-800 mt-2 pt-2 px-2">
                                                        <Link
                                                            href={route('projects.index')}
                                                            onClick={() => setProjectDropdownOpen(false)}
                                                            className="flex items-center space-x-2 text-xs text-indigo-400 hover:text-indigo-300 font-semibold px-2 py-1.5 rounded-lg hover:bg-indigo-500/10 transition-colors"
                                                        >
                                                            <Plus className="w-3.5 h-3.5" />
                                                            <span>View All Workspaces</span>
                                                        </Link>
                                                    </div>
                                                </div>
                                            )}
                                        </>
                                    ) : (
                                        <Link
                                            href={route('projects.show', project.slug)}
                                            className="flex items-center space-x-2.5 bg-slate-900/80 hover:bg-slate-800 border border-slate-800 hover:border-slate-700 rounded-xl px-3.5 py-1.5 text-xs font-semibold text-slate-200 shadow-inner transition-all"
                                        >
                                            <span className="max-w-[140px] truncate">{project.name}</span>
                                            {userRole && (
                                                <span className={`px-2 py-0.5 rounded-md text-[10px] font-extrabold tracking-wider uppercase border ${
                                                    userRole === 'ADMIN' ? 'bg-purple-500/15 text-purple-300 border-purple-500/30' :
                                                    userRole === 'DEVELOPER' ? 'bg-amber-500/15 text-amber-300 border-amber-500/30' :
                                                    'bg-indigo-500/15 text-indigo-300 border-indigo-500/30'
                                                }`}>
                                                    {userRole}
                                                </span>
                                            )}
                                        </Link>
                                    )}
                                </div>
                            )}
                        </div>

                        {/* Navigation Tabs */}
                        <div className="hidden md:flex items-center space-x-1.5">
                            <Link
                                href={route('dashboard')}
                                className={`px-3.5 py-2 rounded-xl text-xs font-semibold transition-all flex items-center space-x-2 ${
                                    route().current('dashboard')
                                        ? 'bg-gradient-to-r from-indigo-600/30 to-purple-600/20 text-white border border-indigo-500/30 shadow-md'
                                        : 'text-slate-400 hover:text-slate-200 hover:bg-slate-900/60'
                                }`}
                            >
                                <LayoutDashboard className="w-4 h-4 text-indigo-400" />
                                <span>Dashboard</span>
                            </Link>

                            <Link
                                href={route('organizations.index')}
                                className={`px-3.5 py-2 rounded-xl text-xs font-semibold transition-all flex items-center space-x-2 ${
                                    route().current('organizations.*')
                                        ? 'bg-gradient-to-r from-indigo-600/30 to-purple-600/20 text-white border border-indigo-500/30 shadow-md'
                                        : 'text-slate-400 hover:text-slate-200 hover:bg-slate-900/60'
                                }`}
                            >
                                <Building2 className="w-4 h-4 text-indigo-400" />
                                <span>Organizations</span>
                            </Link>

                            <Link
                                href={route('projects.index')}
                                className={`px-3.5 py-2 rounded-xl text-xs font-semibold transition-all flex items-center space-x-2 ${
                                    route().current('projects.index') 
                                        ? 'bg-gradient-to-r from-indigo-600/30 to-purple-600/20 text-white border border-indigo-500/30 shadow-md' 
                                        : 'text-slate-400 hover:text-slate-200 hover:bg-slate-900/60'
                                }`}
                            >
                                <FolderKanban className="w-4 h-4 text-indigo-400" />
                                <span>My Projects</span>
                            </Link>

                            <Link
                                href={route('marketplace.index')}
                                className={`px-3.5 py-2 rounded-xl text-xs font-semibold transition-all flex items-center space-x-2 ${
                                    route().current('marketplace.*')
                                        ? 'bg-gradient-to-r from-indigo-600/30 to-purple-600/20 text-white border border-indigo-500/30 shadow-md'
                                        : 'text-slate-400 hover:text-slate-200 hover:bg-slate-900/60'
                                }`}
                            >
                                <Compass className="w-4 h-4 text-emerald-400" />
                                <span>Find Projects</span>
                            </Link>

                            <Link
                                href={route('test-profiles.index')}
                                className={`px-3.5 py-2 rounded-xl text-xs font-semibold transition-all flex items-center space-x-2 ${
                                    route().current('test-profiles.index') 
                                        ? 'bg-gradient-to-r from-indigo-600/30 to-purple-600/20 text-white border border-indigo-500/30 shadow-md' 
                                        : 'text-slate-400 hover:text-slate-200 hover:bg-slate-900/60'
                                }`}
                            >
                                <Smartphone className="w-4 h-4 text-purple-400" />
                                <span>Test Profiles</span>
                            </Link>

                        </div>

                        {/* User Options */}
                        <div className="flex items-center space-x-3">
                            {/* Multi-Theme Switcher Dropdown */}
                            <div className="relative">
                                <button
                                    onClick={() => setThemeDropdownOpen(!themeDropdownOpen)}
                                    title="Switch Color Theme"
                                    className="p-2.5 text-slate-400 hover:text-indigo-400 rounded-xl hover:bg-slate-900/80 border border-slate-800/80 transition-all flex items-center space-x-1.5"
                                >
                                    <Palette className="w-4 h-4 text-indigo-400" />
                                </button>

                                {themeDropdownOpen && (
                                    <div className="absolute right-0 mt-2 w-48 rounded-2xl bg-slate-900 border border-slate-800 shadow-2xl py-2 z-50 animate-in fade-in slide-in-from-top-2 duration-150">
                                        <div className="px-3 py-1 text-[10px] font-extrabold text-slate-500 uppercase tracking-wider">
                                            Select Theme
                                        </div>
                                        {[
                                            { id: 'dark', name: 'Dark Glass', icon: Moon, color: 'text-indigo-400' },
                                            { id: 'light', name: 'Light Modern', icon: Sun, color: 'text-amber-400' },
                                            { id: 'cyber', name: 'Midnight Cyber', icon: Zap, color: 'text-cyan-400' },
                                            { id: 'emerald', name: 'Emerald Gold', icon: Trees, color: 'text-emerald-400' },
                                        ].map((t) => {
                                            const IconComp = t.icon;
                                            return (
                                                <button
                                                    key={t.id}
                                                    onClick={() => {
                                                        setCurrentTheme(t.id);
                                                        setThemeDropdownOpen(false);
                                                    }}
                                                    className={`w-full flex items-center justify-between px-3 py-2 text-xs hover:bg-slate-800/80 transition-colors ${
                                                        currentTheme === t.id ? 'text-indigo-300 font-bold bg-indigo-500/10' : 'text-slate-300'
                                                    }`}
                                                >
                                                    <div className="flex items-center space-x-2">
                                                        <IconComp className={`w-3.5 h-3.5 ${t.color}`} />
                                                        <span>{t.name}</span>
                                                    </div>
                                                    {currentTheme === t.id && (
                                                        <span className="w-1.5 h-1.5 rounded-full bg-indigo-400" />
                                                    )}
                                                </button>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>

                            <Link
                                href={route('notifications.index')}
                                className="relative p-2.5 text-slate-400 hover:text-slate-200 rounded-xl hover:bg-slate-900/80 border border-slate-800/80 transition-all"
                                title="Notifications"
                            >
                                <Bell className="w-4 h-4" />
                                {unreadNotificationCount > 0 && (
                                    <span className="absolute -top-1 -right-1 w-4 h-4 bg-rose-500 text-white font-extrabold text-[9px] rounded-full flex items-center justify-center border border-slate-950 shadow-md animate-pulse">
                                        {unreadNotificationCount > 9 ? '9+' : unreadNotificationCount}
                                    </span>
                                )}
                            </Link>

                            <div className="relative">
                                <button
                                    onClick={() => setUserDropdownOpen(!userDropdownOpen)}
                                    className="flex items-center space-x-2.5 bg-slate-900/80 hover:bg-slate-800 border border-slate-800 rounded-xl px-3 py-1.5 transition-all"
                                >
                                    <div className="w-7 h-7 rounded-lg bg-gradient-to-tr from-indigo-600 to-purple-600 text-white font-black text-xs flex items-center justify-center shadow-md">
                                        {user.name.charAt(0).toUpperCase()}
                                    </div>
                                    <span className="hidden sm:inline-block text-xs font-semibold text-slate-200 max-w-[110px] truncate">
                                        {user.name}
                                    </span>
                                    <ChevronDown className="w-3.5 h-3.5 text-slate-400" />
                                </button>

                                {userDropdownOpen && (
                                    <div className="absolute right-0 mt-2 w-52 rounded-2xl bg-slate-900 border border-slate-800 shadow-2xl py-2 z-50 animate-in fade-in duration-150">
                                        <div className="px-4 py-2.5 border-b border-slate-800">
                                            <p className="text-xs font-bold text-white truncate">{user.name}</p>
                                            <p className="text-[10px] text-slate-400 truncate">{user.email}</p>
                                        </div>

                                        <Link
                                            href={route('profile.edit')}
                                            onClick={() => setUserDropdownOpen(false)}
                                            className="flex items-center space-x-2 px-4 py-2 text-xs text-slate-300 hover:bg-slate-800 transition-colors"
                                        >
                                            <User className="w-4 h-4 text-slate-400" />
                                            <span>Profile Settings</span>
                                        </Link>

                                        <Link
                                            href={route('logout')}
                                            method="post"
                                            as="button"
                                            onClick={() => setUserDropdownOpen(false)}
                                            className="w-full flex items-center space-x-2 px-4 py-2 text-xs text-rose-400 hover:bg-rose-500/10 transition-colors text-left"
                                        >
                                            <LogOut className="w-4 h-4" />
                                            <span>Log Out</span>
                                        </Link>
                                    </div>
                                )}
                            </div>

                            <button
                                onClick={() => setMobileMenuOpen(!mobileMenuOpen)}
                                className="md:hidden p-2 rounded-xl text-slate-400 hover:text-white hover:bg-slate-900"
                            >
                                {mobileMenuOpen ? <X className="w-6 h-6" /> : <Menu className="w-6 h-6" />}
                            </button>
                        </div>

                    </div>
                </div>

                {/* Mobile Menu */}
                {mobileMenuOpen && (
                    <div className="md:hidden bg-slate-950 border-b border-slate-800 px-4 pt-2 pb-4 space-y-2">
                        <Link href={route('dashboard')} className="block px-3 py-2 rounded-xl text-sm font-medium text-slate-200 hover:bg-slate-900">
                            Dashboard
                        </Link>
                        <Link href={route('organizations.index')} className="block px-3 py-2 rounded-xl text-sm font-medium text-slate-200 hover:bg-slate-900">
                            Organizations
                        </Link>
                        <Link href={route('projects.index')} className="block px-3 py-2 rounded-xl text-sm font-medium text-slate-200 hover:bg-slate-900">
                            My Projects
                        </Link>
                        <Link href={route('marketplace.index')} className="block px-3 py-2 rounded-xl text-sm font-medium text-slate-200 hover:bg-slate-900">
                            Find Projects
                        </Link>
                        <Link href={route('test-profiles.index')} className="block px-3 py-2 rounded-xl text-sm font-medium text-slate-200 hover:bg-slate-900">
                            Test Profiles
                        </Link>
                    </div>
                )}

                {/* Unified Project Sub-Navigation */}
                {project?.slug && (
                    <div className="border-t border-slate-800/60 bg-slate-950/60">
                        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                            <div aria-label="Project navigation" className="flex items-center gap-1 overflow-x-auto py-2">
                                {[
                                    { label: 'Overview', href: route('projects.show', project.slug), active: route().current('projects.show'), icon: FolderKanban },
                                    { label: 'Paths', href: route('projects.paths.index', project.slug), active: route().current('projects.paths.*'), icon: PlayCircle },
                                    ...(userRole !== 'TESTER'
                                        ? [{ label: 'Pages', href: route('projects.pages.index', project.slug), active: route().current('projects.pages.*'), icon: FileText }]
                                        : []),
                                    { label: 'Submissions', href: route('projects.submissions.index', project.slug), active: route().current('projects.submissions.*'), icon: FileText },
                                    ...(userRole !== 'TESTER'
                                        ? [{ label: 'Issues', href: route('projects.issues.index', project.slug), active: route().current('projects.issues.*') || route().current('issues.*'), icon: CheckSquare }]
                                        : []),
                                    { label: 'Profiles', href: route('projects.test-profiles.index', project.slug), active: route().current('projects.test-profiles.*'), icon: Smartphone },
                                    { label: 'Members', href: route('projects.members.index', project.slug), active: route().current('projects.members.*'), icon: Users },
                                ].map(({ label, href, active, icon: Icon }) => (
                                    <Link
                                        key={label}
                                        href={href}
                                        aria-current={active ? 'page' : undefined}
                                        className={`inline-flex shrink-0 items-center gap-1.5 rounded-xl px-3 py-1.5 text-xs font-semibold transition-all ${
                                            active
                                                ? 'border border-indigo-500/40 bg-indigo-600/20 text-indigo-300 shadow-sm'
                                                : 'text-slate-400 hover:bg-slate-900/60 hover:text-slate-200'
                                        }`}
                                    >
                                        <Icon className="h-3.5 w-3.5" />
                                        <span>{label}</span>
                                    </Link>
                                ))}
                            </div>
                        </div>
                    </div>
                )}
            </nav>

            {/* Optional Header */}
            {header && (
                <header className="relative z-10 bg-slate-900/40 border-b border-slate-800/60 py-6">
                    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                        {header}
                    </div>
                </header>
            )}

            {/* Main Content Area */}
            <main className="relative z-10 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
                {children}
            </main>
        </div>
    );
}
