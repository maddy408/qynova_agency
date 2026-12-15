import IncomeExpenseManager from '../components/IncomeExpenseManager';
import { incomeApi } from '../api/incomeExpenseApi';

export default function IncomePage() {
  return <IncomeExpenseManager kind="income" api={incomeApi} title="Income" />;
}
